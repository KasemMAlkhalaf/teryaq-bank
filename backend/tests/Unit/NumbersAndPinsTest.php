<?php

namespace Tests\Unit;

use App\Modules\Identity\Services\PinService;
use App\Modules\Ledger\Services\LedgerAccounts;
use PHPUnit\Framework\TestCase;

class NumbersAndPinsTest extends TestCase
{
    public function test_wallet_numbers_carry_a_luhn_check_digit(): void
    {
        $this->assertTrue(LedgerAccounts::isValidWalletNumber('700000000013'));
        // One digit mistyped, or two neighbours swapped, is caught.
        $this->assertFalse(LedgerAccounts::isValidWalletNumber('700000000014'));
        $this->assertFalse(LedgerAccounts::isValidWalletNumber('700000000031'));
        $this->assertFalse(LedgerAccounts::isValidWalletNumber('7000000000'));
        $this->assertFalse(LedgerAccounts::isValidWalletNumber('SYS-FEES'));
    }

    public function test_weak_pins(): void
    {
        foreach (['000000', '999999', '123456', '234567', '987654', '543210'] as $weak) {
            $this->assertTrue(PinService::isWeak($weak), $weak);
        }
        foreach (['246810', '135792', '908172', '112233'] as $ok) {
            $this->assertFalse(PinService::isWeak($ok), $ok);
        }
    }
}
