<?php

namespace Modules\Core\Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Core\Services\MasterDataService;

class MasterDataSeeder extends Seeder
{
    public function run(): void
    {
        app(MasterDataService::class)->seedDefaults();
    }
}
