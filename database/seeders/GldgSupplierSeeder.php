<?php

namespace Database\Seeders;

use App\Models\Supplier;
use App\Services\Import\Drivers\Gldg\GldgDriver;
use Illuminate\Database\Seeder;

class GldgSupplierSeeder extends Seeder
{
    public function run(): void
    {
        Supplier::updateOrCreate(['code' => 'gldg'], [
            'name' => 'GLDG (Global Distribution)',
            'driver' => GldgDriver::class,
            'priority' => 100,
            'config' => [
                'locale' => 'ka',

                // the JSON import page reads this supplier's files with GldgJson
                'json_format' => 'gldg',

                // without an rrp the dealer price is raised by this share
                'no_rrp_percent' => 25,
                'stock_when_available' => 5,
                'min_price' => 70,
            ],

            // the reader already works out the shelf price (rrp or dealer + 25%)
            'markup' => [],
        ]);
    }
}
