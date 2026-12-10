<?php

namespace App\Modules\Wallets\Services;

use App\Modules\Identity\Models\User;
use App\Modules\Ledger\Enums\AccountStatus;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Shared\Exceptions\DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * KYC limits (config bank.kyc.levels) and the other "may this money move"
 * rules. Call inside the posting transaction, after the wallet row is
 * locked, so two parallel payments can't both slip under a limit.
 *
 * Outgoing usage = debits of the wallet (except reversals) minus credits by
 * reversals (a cancelled cash-out gives its allowance back), counted per day
 * and per month in Damascus time.
 */
class Limits
{
    /** @return array{day: int, month: int} minor units already sent */
    public function usage(LedgerAccount $wallet): array
    {
        $tz = (string) config('bank.timezone');
        $day = Carbon::now($tz)->startOfDay()->utc();
        $month = Carbon::now($tz)->startOfMonth()->utc();

        $row = DB::selectOne(<<<'SQL'
            SELECT
              COALESCE(SUM(CASE WHEN v.posted_at >= ? THEN v.amount END), 0) AS day,
              COALESCE(SUM(v.amount), 0) AS month
            FROM (
              SELECT e.posted_at,
                     CASE WHEN l.direction = 'debit' AND e.type <> 'reversal' THEN l.amount_minor
                          WHEN l.direction = 'credit' AND e.type = 'reversal' THEN -l.amount_minor
                          ELSE 0 END AS amount
              FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id
              WHERE l.account_id = ? AND e.posted_at >= ?
            ) v
            SQL, [$day, $wallet->id, $month]);

        return ['day' => max(0, (int) $row->day), 'month' => max(0, (int) $row->month)];
    }

    /** @return array<string, int> what the customer may still send / hold */
    public function remaining(User $user, LedgerAccount $wallet): array
    {
        $limits = self::forLevel((int) $user->kyc_level);
        $usage = $this->usage($wallet);

        return [
            'daily_out_minor' => max(0, $limits['daily_out_minor'] - $usage['day']),
            'monthly_out_minor' => max(0, $limits['monthly_out_minor'] - $usage['month']),
            'balance_room_minor' => max(0, $limits['max_balance_minor'] - $wallet->balance_minor),
        ];
    }

    /** [total] = amount + fee leaving the wallet. */
    public function assertCanSend(User $user, LedgerAccount $wallet, int $total): void
    {
        if (! $user->isActive()) {
            throw new DomainException('account_suspended', 'حسابك موقوف. تواصل مع الدعم.', 403);
        }
        if ($wallet->status !== AccountStatus::Active) {
            throw new DomainException('account_frozen', 'محفظتك مجمّدة ولا تقبل عمليات. تواصل مع الدعم.', 409);
        }
        if ($user->onSecurityHold()) {
            throw new DomainException(
                'security_hold',
                'حفاظاً على أمانك بعد إعادة تعيين كلمة المرور أو الرقم السري، لا يمكن إرسال أموال قبل '.$user->security_hold_until->setTimezone(config('bank.timezone'))->format('Y-m-d H:i').'.',
                403,
                ['until' => $user->security_hold_until->toIso8601String()],
            );
        }

        $limits = self::forLevel((int) $user->kyc_level);
        $usage = $this->usage($wallet);
        if ($limits['daily_out_minor'] < $usage['day'] + $total) {
            throw new DomainException('limit_daily', 'تجاوزت الحد اليومي لمستوى توثيقك. وثّق هويتك لرفع الحد.', 422, [
                'limit_minor' => $limits['daily_out_minor'], 'remaining_minor' => max(0, $limits['daily_out_minor'] - $usage['day']),
            ]);
        }
        if ($limits['monthly_out_minor'] < $usage['month'] + $total) {
            throw new DomainException('limit_monthly', 'تجاوزت الحد الشهري لمستوى توثيقك. وثّق هويتك لرفع الحد.', 422, [
                'limit_minor' => $limits['monthly_out_minor'], 'remaining_minor' => max(0, $limits['monthly_out_minor'] - $usage['month']),
            ]);
        }
    }

    /** The recipient's level caps how much their wallet may hold. */
    public function assertCanReceive(LedgerAccount $wallet, int $amount): void
    {
        if ($wallet->status !== AccountStatus::Active) {
            throw new DomainException('recipient_unavailable', 'لا يمكن استقبال أموال في هذه المحفظة حالياً.', 409);
        }
        $level = (int) ($wallet->owner?->kyc_level ?? 0);
        $max = self::forLevel($level)['max_balance_minor'];
        if ($wallet->balance_minor + $amount > $max) {
            throw new DomainException('recipient_limit', 'لا تتسع محفظة المستلم لهذا المبلغ حسب مستوى توثيقه.', 422);
        }
    }

    public static function assertMinimum(int $amount): void
    {
        $min = (int) config('bank.min_amount_minor');
        if ($amount < $min) {
            throw new DomainException('amount_too_small', 'المبلغ أقل من الحد الأدنى ('.number_format($min / 100).' ل.س).', 422);
        }
    }

    /** @return array{label_ar: string, max_balance_minor: int, daily_out_minor: int, monthly_out_minor: int} */
    public static function forLevel(int $level): array
    {
        return config("bank.kyc.levels.$level") ?? config('bank.kyc.levels.0');
    }
}
