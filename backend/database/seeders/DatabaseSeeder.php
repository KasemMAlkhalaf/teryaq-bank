<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /** `php artisan db:seed`: essentials everywhere; fictional demo data only outside production. */
    public function run(): void
    {
        $this->call(EssentialsSeeder::class);

        if (! app()->isProduction()) {
            $this->call(DemoBankSeeder::class);
        }
    }
}
