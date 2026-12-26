<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed reference data only. Never create users here: staff are created with
     * `php artisan northname:staff-invite`, customers register themselves.
     */
    public function run(): void
    {
        $this->call(CatalogueSeeder::class);
        $this->call(VatRatesSeeder::class);
    }
}
