<?php

namespace App\Modules\Wallets\Services;

use App\Modules\Identity\Models\User;
use App\Modules\Ledger\Enums\AccountType;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Services\LedgerAccounts;
use App\Shared\Exceptions\DomainException;
use App\Shared\Support\SyrianPhone;

/**
 * Finds the customer wallet a payment goes to, from what the sender typed:
 * a Syrian mobile number in any usual form, or a 12-digit wallet number.
 */
class RecipientResolver
{
    public function resolve(string $to): LedgerAccount
    {
        $digits = preg_replace('/[\s\-]/', '', SyrianPhone::westernDigits(trim($to)));

        if (preg_match('/^70\d{10}$/', $digits)) {
            if (! LedgerAccounts::isValidWalletNumber($digits)) {
                throw new DomainException('wallet_number_invalid', 'رقم المحفظة غير صحيح، تحقق منه.', 422);
            }
            $wallet = LedgerAccount::where('number', $digits)->where('type', AccountType::CustomerWallet)->with('owner')->first();
        } elseif ($phone = SyrianPhone::normalize($digits)) {
            $wallet = User::where('phone', $phone)->first()?->wallet()->with('owner')->first();
        } else {
            throw new DomainException('recipient_invalid', 'أدخل رقم موبايل سوري أو رقم محفظة.', 422);
        }

        if ($wallet === null || ! $wallet->owner?->isActive()) {
            throw new DomainException('recipient_not_found', 'لا توجد محفظة ترياق بنك بهذا الرقم.', 404);
        }

        return $wallet;
    }

    /** "سارة محمود" -> "سارة م.": enough to confirm, not enough to collect names. */
    public static function maskName(?string $name): string
    {
        $parts = preg_split('/\s+/u', trim((string) $name)) ?: [];
        // Demo names look like "عميل تجريبي - رامي": use the part after the dash.
        if (str_contains((string) $name, ' - ')) {
            $parts = preg_split('/\s+/u', trim(explode(' - ', (string) $name, 2)[1]));
        }
        $first = $parts[0] ?? '';
        $last = count($parts) > 1 ? mb_substr(end($parts), 0, 1).'.' : '';

        return trim("$first $last");
    }
}
