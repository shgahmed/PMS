<?php

namespace Modules\Rental\Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Rental\Models\ChargeType;

class RentalDatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $types = [
            ['gas', 'Gas bill', 'গ্যাস বিল'],
            ['water', 'Water bill', 'পানির বিল'],
            ['parking', 'Parking', 'পার্কিং'],
            ['generator', 'Generator', 'জেনারেটর'],
            ['security', 'Security', 'নিরাপত্তা'],
            ['cleaning', 'Cleaning', 'পরিচ্ছন্নতা'],
            ['internet', 'Internet / cable', 'ইন্টারনেট / ক্যাবল'],
            ['other', 'Other charge', 'অন্যান্য'],
        ];

        foreach ($types as $i => [$code, $name, $bn]) {
            ChargeType::firstOrCreate(['code' => $code], ['name' => $name, 'name_bn' => $bn, 'sort_order' => $i + 1]);
        }

        $this->call(TaskTemplateSeeder::class);
    }
}
