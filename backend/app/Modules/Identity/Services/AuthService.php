<?php

namespace App\Modules\Identity\Services;

use App\Modules\Identity\Enums\CodePurpose;
use App\Modules\Identity\Enums\RoleName;
use App\Modules\Identity\Events\PhoneVerified;
use App\Modules\Identity\Models\LoginChallenge;
use App\Modules\Identity\Models\User;
use App\Shared\Audit\Audit;
use App\Shared\Exceptions\DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Registration and two-step sign-in: password, then an SMS code to the
 * account's number. A token is only ever issued after both.
 */
class AuthService
{
    public function __construct(
        private readonly VerificationCodeService $codes,
        private readonly Audit $audit,
    ) {}

    /** @param array{name: string, phone: string, password: string, email?: ?string, locale?: ?string} $data */
    public function register(array $data): User
    {
        return DB::transaction(function () use ($data) {
            $user = User::create([
                'name' => $data['name'],
                'phone' => $data['phone'],
                'email' => $data['email'] ?? null,
                'password' => $data['password'],
                'locale' => $data['locale'] ?? 'ar',
            ]);
            $user->forceFill(['status' => User::STATUS_ACTIVE, 'kyc_level' => 0])->save();
            $user->assignRole(RoleName::Customer);

            return $user;
        });
    }

    /** Step 1: checks the password. Same answer for unknown numbers and wrong passwords. */
    public function checkPassword(string $phone, string $password): User
    {
        $user = User::where('phone', $phone)->first();

        // Hash even when the number is unknown, so response time doesn't
        // reveal which numbers have accounts.
        static $dummy;
        $dummy ??= Hash::make('teryaq-bank-timing-guard');
        $valid = Hash::check($password, $user?->password ?? $dummy);
        if (! $user || ! $valid) {
            throw new DomainException('invalid_credentials', 'رقم الهاتف أو كلمة المرور غير صحيحة.', 401);
        }
        if (! $user->isActive()) {
            throw new DomainException('account_suspended', 'حسابك موقوف. تواصل مع الدعم.', 403);
        }

        return $user;
    }

    /**
     * Opens a challenge and texts a code. If a code went out less than a
     * minute ago, that code still works: the challenge opens without a new SMS.
     *
     * @return array{challenge: LoginChallenge, code: ?string, sent: bool}
     */
    public function startChallenge(User $user, string $device, ?string $ip): array
    {
        $code = null;
        $sent = true;
        try {
            $code = $this->codes->send($user->phone, CodePurpose::Login);
        } catch (DomainException $e) {
            if ($e->errorCode !== 'code_cooldown') {
                throw $e;
            }
            $sent = false;
        }

        $challenge = LoginChallenge::create([
            'user_id' => $user->id,
            'device' => mb_substr($device, 0, 100) ?: null,
            'ip_address' => $ip,
            'expires_at' => now()->addMinutes((int) config('bank.login_challenge_minutes')),
        ]);

        return ['challenge' => $challenge, 'code' => $code, 'sent' => $sent];
    }

    /**
     * Step 2: the SMS code completes the challenge. The first completed
     * sign-in also confirms the number (and so opens the wallet).
     */
    public function completeChallenge(string $challengeId, string $code): User
    {
        $challenge = LoginChallenge::query()->open()->with('user')->find($challengeId);
        // An unknown, used or expired challenge looks like a wrong code.
        if (! $challenge || ! $challenge->user->isActive()) {
            throw new DomainException('code_invalid', 'الرمز غير صحيح أو انتهت صلاحيته.', 422);
        }
        $user = $challenge->user;

        $this->codes->verify($user->phone, CodePurpose::Login, $code);

        return DB::transaction(function () use ($challenge, $user) {
            $claimed = LoginChallenge::whereKey($challenge->id)->whereNull('completed_at')
                ->update(['completed_at' => now()]);
            if ($claimed === 0) {
                throw new DomainException('code_invalid', 'الرمز غير صحيح أو انتهت صلاحيته.', 422);
            }

            $user->forceFill(['last_login_at' => now()])->save();
            $this->markPhoneVerified($user);
            $this->audit->record('auth.login', $user, ['device' => $challenge->device], $user);

            return $user;
        });
    }

    /** Receiving an SMS on the number proves the user holds it. */
    public function markPhoneVerified(User $user): void
    {
        if ($user->phone_verified_at !== null) {
            return;
        }
        $user->forceFill([
            'phone_verified_at' => now(),
            'kyc_level' => max(1, (int) $user->kyc_level),
        ])->save();
        $this->audit->record('auth.phone_verified', $user, actor: $user);
        event(new PhoneVerified($user));
    }

    /** A new API token; [device] names it so the user can see their sessions later. */
    public function issueToken(User $user, string $device): string
    {
        $minutes = (int) config('sanctum.expiration');

        return $user->createToken(
            mb_substr($device, 0, 100) ?: 'app',
            ['*'],
            $minutes > 0 ? now()->addMinutes($minutes) : null,
        )->plainTextToken;
    }
}
