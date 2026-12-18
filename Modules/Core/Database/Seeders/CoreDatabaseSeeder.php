<?php

namespace Modules\Core\Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Core\Models\Organization;

class CoreDatabaseSeeder extends Seeder
{
    public function run(): void
    {
        Organization::firstOrCreate(['name' => config('app.name', 'PMS')], [
            'settings' => ['currency' => 'BDT', 'timezone' => 'Asia/Dhaka'],
        ]);

        $this->call(RolePermissionSeeder::class);
        $this->call(ExpenseCategorySeeder::class);
        $this->call(MasterDataSeeder::class);
    }
}
