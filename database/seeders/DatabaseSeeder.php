<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Rental\Database\Seeders\RentalDatabaseSeeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database (idempotent).
     * Module seeders are added here as each phase is built.
     */
    public function run(): void
    {
        $this->call(CoreDatabaseSeeder::class);

        if (config('cpms.modules.rental')) {
            $this->call(RentalDatabaseSeeder::class);
        }
    }
}
