<?php

namespace Database\Seeders;

use App\Models\TaxRate;
use Illuminate\Database\Seeder;

class GhanaStandardTaxRatesSeeder extends Seeder
{
    public function run(): void
    {
        $rates = [
            [
                'name' => 'NHIL',
                'code' => 'NHIL',
                'rate' => 2.5,
                'is_compound' => false,
                'position' => 1,
                'is_active' => true,
            ],
            [
                'name' => 'GETFund Levy',
                'code' => 'GETFUND',
                'rate' => 2.5,
                'is_compound' => false,
                'position' => 2,
                'is_active' => true,
            ],
            [
                'name' => 'VAT',
                'code' => 'VAT',
                'rate' => 15,
                'is_compound' => false,
                'position' => 3,
                'is_active' => true,
            ],
        ];

        foreach ($rates as $rate) {
            TaxRate::firstOrCreate(['code' => $rate['code']], $rate);
        }
    }
}
