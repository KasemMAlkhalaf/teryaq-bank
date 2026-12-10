<?php

namespace App\Modules\Identity\Services;

use App\Modules\Identity\Enums\CodePurpose;
use App\Modules\Identity\Models\VerificationCode;
use App\Modules\Notifications\Sms\SmsSender;
use App\Shared\Exceptions\DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Issues and checks 6-digit SMS codes.
 *
 * - Codes expire (5 min) and are single use. Issuing a new one cancels the old.
 * - Only an HMAC (keyed with APP_KEY) is stored.
 * - At most 5 wrong guesses per code, one code per minute and 5 per hour per
 *   number and purpose, on top of the per-IP route throttles.
 */
class VerificationCodeService
{
    public function __construct(private readonly SmsSender $sms) {}

    /**
     * Sends a new code. Returns it in plain text so local development can show
     * it ({@see self::exposesCodes()}); callers must not return it otherwise.
     */
    public function send(string $phone, CodePurpose $purpose): string
    {
        $config = config('bank.verification');

        $recent = VerificationCode::where('phone', $phone)
            ->where('purpose', $purpose)
            ->where('created_at', '>', now()->subHour())
            ->orderByDesc('created_at')
            ->get(['created_at']);

        if ($recent->isNotEmpty()) {
            $wait = (int) ceil($config['resend_seconds'] - $recent->first()->created_at->diffInSeconds(now()));
            if ($wait > 0) {
                throw new DomainException('code_cooldown', "انتظر {$wait} ثانية قبل طلب رمز جديد.", 429, ['retry_after' => $wait]);
            }
        }
        if ($recent->count() >= $config['max_per_hour']) {
            throw new DomainException('code_limit', 'طلبت رموزاً كثيرة. حاول بعد ساعة.', 429);
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        DB::transaction(function () use ($phone, $purpose, $code, $config) {
            // Only the newest code works.
            VerificationCode::where('phone', $phone)->where('purpose', $purpose)->usable()
                ->update(['expires_at' => now()]);

            VerificationCode::create([
                'phone' => $phone,
                'purpose' => $purpose,
                'code_hash' => $this->hash($phone, $purpose, $code),
                'expires_at' => now()->addMinutes($config['ttl_minutes']),
                'ip_address' => request()?->ip(),
            ]);
        });

        $this->sms->send($phone, $purpose->message($code, $config['ttl_minutes']));

        return $code;
    }

    /** Consumes the code if right; throws code_invalid / code_locked otherwise. */
    public function verify(string $phone, CodePurpose $purpose, string $code): void
    {
        $max = config('bank.verification.max_attempts');

        // Decide inside a row lock, throw after commit: a wrong guess must
        // still count even though the request fails.
        $result = DB::transaction(function () use ($phone, $purpose, $code, $max) {
            $row = VerificationCode::where('phone', $phone)->where('purpose', $purpose)->usable()
                ->orderByDesc('id')->lockForUpdate()->first();

            if (! $row) {
                return 'invalid';
            }
            if ($row->attempts >= $max) {
                return 'locked';
            }
            if (! hash_equals($row->code_hash, $this->hash($phone, $purpose, $code))) {
                $row->increment('attempts');

                return $row->attempts >= $max ? 'locked' : 'invalid';
            }
            $row->forceFill(['consumed_at' => now()])->save();

            return 'ok';
        });

        match ($result) {
            'ok' => null,
            'locked' => throw new DomainException('code_locked', 'تجاوزت عدد المحاولات. اطلب رمزاً جديداً.', 429),
            default => throw new DomainException('code_invalid', 'الرمز غير صحيح أو انتهت صلاحيته.', 422),
        };
    }

    /**
     * Local development without a real SMS provider: the API may hand the code
     * back (meta.dev_code) so the apps can be tried end to end. Also on the
     * public demo (APP_ENV=demo, fictional data only). Never in any
     * other environment, and never once a real provider is configured.
     */
    public function exposesCodes(): bool
    {
        return app()->environment('local', 'testing', 'demo') && ! $this->sms->deliversToPhones();
    }

    private function hash(string $phone, CodePurpose $purpose, string $code): string
    {
        return hash_hmac('sha256', $phone.'|'.$purpose->value.'|'.$code, (string) config('app.key'));
    }
}
