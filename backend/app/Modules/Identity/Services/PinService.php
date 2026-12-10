<?php

namespace App\Modules\Identity\Services;

use App\Modules\Identity\Enums\CodePurpose;
use App\Modules\Identity\Models\User;
use App\Shared\Audit\Audit;
use App\Shared\Exceptions\DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * The 6-digit transaction PIN that approves money movements (from Phase 2).
 *
 * - Stored hashed like a password; never logged (Audit redacts `pin`).
 * - 5 wrong tries lock it for 30 minutes (config bank.pin).
 * - A forgotten PIN is reset with an SMS code, which starts a security hold:
 *   no money leaves the account for 24 hours.
 */
class PinService
{
    public function __construct(
        private readonly VerificationCodeService $codes,
        private readonly Audit $audit,
    ) {}

    /** Weak PINs people guess first: one repeated digit, or a run up or down. */
    public static function isWeak(string $pin): bool
    {
        if (count(array_unique(str_split($pin))) === 1) {
            return true;
        }

        return str_contains('0123456789', $pin) || str_contains('9876543210', $pin);
    }

    /** First PIN, or a change (which needs the current one). */
    public function set(User $user, string $pin, ?string $current): void
    {
        $changing = $user->hasPin();
        if ($changing) {
            if ($current === null || $current === '') {
                throw new DomainException('current_pin_required', 'أدخل الرقم السري الحالي.', 422);
            }
            $this->verify($user, $current);
        }

        $this->store($user, $pin);
        $this->audit->record($changing ? 'auth.pin_changed' : 'auth.pin_set', $user, actor: $user);
    }

    /** Throws pin_not_set, pin_locked or pin_invalid; resets the counter on success. */
    public function verify(User $user, string $pin): void
    {
        $max = (int) config('bank.pin.max_attempts');

        // Decide under a row lock and throw after commit: a wrong try must
        // still count although the request fails.
        $result = DB::transaction(function () use ($user, $pin, $max) {
            $row = User::whereKey($user->id)->lockForUpdate()->first();
            if ($row->pin_hash === null) {
                return 'not_set';
            }
            if ($row->pin_locked_until?->isFuture()) {
                return 'locked';
            }
            if (! Hash::check($pin, $row->pin_hash)) {
                $attempts = $row->pin_failed_attempts + 1;
                if ($attempts >= $max) {
                    $row->forceFill([
                        'pin_failed_attempts' => 0,
                        'pin_locked_until' => now()->addMinutes((int) config('bank.pin.lock_minutes')),
                    ])->save();
                    $this->audit->record('auth.pin_locked', $row, actor: $row);

                    return 'locked';
                }
                $row->forceFill(['pin_failed_attempts' => $attempts])->save();

                return 'invalid:'.($max - $attempts);
            }
            if ($row->pin_failed_attempts > 0 || $row->pin_locked_until !== null) {
                $row->forceFill(['pin_failed_attempts' => 0, 'pin_locked_until' => null])->save();
            }

            return 'ok';
        });
        $user->refresh();

        if ($result === 'ok') {
            return;
        }
        if ($result === 'not_set') {
            throw new DomainException('pin_not_set', 'أنشئ رقماً سرياً للعمليات أولاً.', 409);
        }
        if ($result === 'locked') {
            $minutes = max(1, (int) ceil(now()->diffInMinutes($user->pin_locked_until)));
            throw new DomainException(
                'pin_locked',
                "أُوقف الرقم السري مؤقتاً بسبب محاولات خاطئة. حاول بعد {$minutes} دقيقة أو أعد تعيينه.",
                423,
                ['locked_until' => $user->pin_locked_until->toIso8601String()],
            );
        }
        $left = (int) substr($result, strlen('invalid:'));
        throw new DomainException('pin_invalid', "الرقم السري غير صحيح. بقي لك {$left} محاولات.", 422, ['attempts_left' => $left]);
    }

    public function sendResetCode(User $user): string
    {
        return $this->codes->send($user->phone, CodePurpose::PinReset);
    }

    public function reset(User $user, string $code, string $pin): void
    {
        if (self::isWeak($pin)) {
            throw self::weak();
        }
        $this->codes->verify($user->phone, CodePurpose::PinReset, $code);

        DB::transaction(function () use ($user, $pin) {
            $this->store($user, $pin);
            $user->forceFill(['security_hold_until' => now()->addHours((int) config('bank.security_hold_hours'))])->save();
            $this->audit->record('auth.pin_reset', $user, actor: $user);
        });
    }

    private function store(User $user, string $pin): void
    {
        if (self::isWeak($pin)) {
            throw self::weak();
        }
        $user->forceFill([
            'pin_hash' => Hash::make($pin),
            'pin_set_at' => now(),
            'pin_failed_attempts' => 0,
            'pin_locked_until' => null,
        ])->save();
    }

    private static function weak(): DomainException
    {
        return new DomainException('pin_weak', 'الرقم السري سهل التخمين. تجنّب الأرقام المتكررة أو المتسلسلة.', 422);
    }
}
