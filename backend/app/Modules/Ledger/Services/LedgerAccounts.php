<?php

namespace App\Modules\Ledger\Services;

use App\Modules\Identity\Models\User;
use App\Modules\Ledger\Enums\AccountStatus;
use App\Modules\Ledger\Enums\AccountType;
use App\Modules\Ledger\Enums\Side;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Shared\Audit\Audit;
use App\Shared\Exceptions\DomainException;
use Illuminate\Support\Facades\DB;

/** Opening, finding, freezing and unfreezing ledger accounts. */
class LedgerAccounts
{
    public function __construct(private readonly Audit $audit) {}

    /** The customer's wallet in the bank currency; opened once, then returned. */
    public function openWallet(User $user): LedgerAccount
    {
        $currency = (string) config('bank.currency');

        return DB::transaction(function () use ($user, $currency) {
            // Serialize on the user row so two requests can't both open one.
            User::whereKey($user->id)->lockForUpdate()->first();
            $existing = LedgerAccount::where('owner_user_id', $user->id)
                ->where('type', AccountType::CustomerWallet)
                ->where('currency', $currency)
                ->first();
            if ($existing) {
                return $existing;
            }

            $account = new LedgerAccount;
            $account->forceFill([
                'number' => self::nextWalletNumber(),
                'type' => AccountType::CustomerWallet,
                'owner_user_id' => $user->id,
                'currency' => $currency,
                // A wallet is money the bank owes the customer: a liability,
                // which credits increase.
                'normal_side' => Side::Credit,
                'status' => AccountStatus::Active,
                'allow_negative' => false,
                'balance_minor' => 0,
            ])->save();
            $this->audit->record('account.opened', $account, ['type' => 'customer_wallet'], $user);

            return $account;
        });
    }

    /** One of the bank's own accounts (config bank.system_accounts). */
    public function system(string $number): LedgerAccount
    {
        return LedgerAccount::where('number', $number)->where('type', AccountType::System)->firstOrFail();
    }

    /** Creates any missing system account. Safe to run any time. */
    public function ensureSystemAccounts(): void
    {
        foreach (config('bank.system_accounts') as $number => $def) {
            $account = LedgerAccount::firstOrNew(['number' => $number]);
            $account->forceFill([
                'type' => AccountType::System,
                'name_ar' => $def['name_ar'],
                'currency' => $account->currency ?? (string) config('bank.currency'),
                'normal_side' => $account->normal_side ?? Side::from($def['normal']),
                'allow_negative' => (bool) ($def['allow_negative'] ?? false),
                'status' => $account->status ?? AccountStatus::Active,
                'balance_minor' => $account->balance_minor ?? 0,
            ])->save();
        }
    }

    public function freeze(LedgerAccount $account, string $reason, User $actor): LedgerAccount
    {
        if ($account->type === AccountType::System) {
            throw new DomainException('system_account', 'لا يمكن تجميد حسابات البنك الداخلية.', 409);
        }
        if ($account->status !== AccountStatus::Active) {
            throw new DomainException('not_active', 'الحساب ليس فعّالاً.', 409);
        }

        return DB::transaction(function () use ($account, $reason, $actor) {
            $account->forceFill(['status' => AccountStatus::Frozen, 'frozen_at' => now(), 'frozen_reason' => $reason])->save();
            $this->audit->record('account.frozen', $account, ['reason' => $reason], $actor);

            return $account;
        });
    }

    public function unfreeze(LedgerAccount $account, User $actor): LedgerAccount
    {
        if ($account->status !== AccountStatus::Frozen) {
            throw new DomainException('not_frozen', 'الحساب غير مجمّد.', 409);
        }

        return DB::transaction(function () use ($account, $actor) {
            $reason = $account->frozen_reason;
            $account->forceFill(['status' => AccountStatus::Active, 'frozen_at' => null, 'frozen_reason' => null])->save();
            $this->audit->record('account.unfrozen', $account, ['was' => $reason], $actor);

            return $account;
        });
    }

    /**
     * 12 digits: "70", a 9-digit sequence, and a Luhn check digit, so a
     * mistyped number is caught before any lookup (Phase 2 transfers).
     */
    public static function nextWalletNumber(): string
    {
        $seq = (int) DB::selectOne("select nextval('wallet_number_seq') as n")->n;
        $body = '70'.str_pad((string) $seq, 9, '0', STR_PAD_LEFT);

        return $body.self::luhnDigit($body);
    }

    public static function isValidWalletNumber(string $number): bool
    {
        return (bool) preg_match('/^70\d{10}$/', $number)
            && self::luhnDigit(substr($number, 0, -1)) === substr($number, -1);
    }

    private static function luhnDigit(string $body): string
    {
        $sum = 0;
        $double = true; // the check digit will sit to the right
        for ($i = strlen($body) - 1; $i >= 0; $i--) {
            $d = (int) $body[$i];
            if ($double) {
                $d *= 2;
                if ($d > 9) {
                    $d -= 9;
                }
            }
            $sum += $d;
            $double = ! $double;
        }

        return (string) ((10 - $sum % 10) % 10);
    }
}
