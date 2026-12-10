<?php

namespace Database\Seeders;

use App\Modules\Ledger\Services\LedgerAccounts;
use Illuminate\Database\Seeder;

/**
 * What every environment needs (production included): roles and
 * permissions, and the bank's own ledger accounts. Safe to run any time.
 */
class EssentialsSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(RolesAndPermissionsSeeder::class);
        app(LedgerAccounts::class)->ensureSystemAccounts();
    }
}
