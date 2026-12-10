<?php

namespace App\Modules\Ledger\Enums;

enum AccountType: string
{
    case CustomerWallet = 'customer_wallet';
    case MerchantWallet = 'merchant_wallet'; // Phase 3
    case AgentWallet = 'agent_wallet';
    case System = 'system';

    public function label(): string
    {
        return match ($this) {
            self::CustomerWallet => 'محفظة عميل',
            self::MerchantWallet => 'محفظة تاجر',
            self::AgentWallet => 'رصيد وكيل',
            self::System => 'حساب البنك',
        };
    }
}
