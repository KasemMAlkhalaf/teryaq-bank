<?php

namespace App\Shared\Audit;

use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Records security- and money-relevant actions: sign-ins, suspensions, role
 * changes, password and PIN resets, account freezes, ledger corrections.
 *
 *   app(Audit::class)->record('account.frozen', $account, ['reason' => '...']);
 *
 * Privacy: values under secret-looking keys (password, token, code...) are
 * replaced before writing, and phone numbers are kept only where the action
 * is about that number.
 */
class Audit
{
    private const REDACTED = '[محذوف]';

    private const SECRET_KEYS = ['password', 'password_confirmation', 'current_password', 'token', 'code', 'secret', 'otp', 'pin', 'pin_confirmation', 'current_pin'];

    /** @param array<string, mixed> $properties */
    public function record(string $action, ?Model $subject = null, array $properties = [], ?User $actor = null): AuditLog
    {
        $request = app()->runningInConsole() && ! app()->runningUnitTests() ? null : request();
        $actor ??= $request?->user();

        return AuditLog::create([
            'actor_id' => $actor?->getKey(),
            'action' => $action,
            'subject_type' => $subject ? self::subjectType($subject) : null,
            'subject_id' => $subject?->getKey(),
            'properties' => $properties === [] ? null : self::redact($properties),
            'ip_address' => $request?->ip(),
            'user_agent' => $request ? mb_substr((string) $request->userAgent(), 0, 255) : null,
        ]);
    }

    /** "App\Modules\Ledger\Models\LedgerAccount" -> "ledger_account". */
    public static function subjectType(Model $subject): string
    {
        return Str::snake(class_basename($subject));
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    public static function redact(array $values): array
    {
        foreach ($values as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::SECRET_KEYS, true)) {
                $values[$key] = self::REDACTED;
            } elseif (is_array($value)) {
                $values[$key] = self::redact($value);
            }
        }

        return $values;
    }
}
