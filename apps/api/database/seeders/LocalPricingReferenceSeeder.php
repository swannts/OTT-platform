<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Provides the Bangladesh reference records required by local plan pricing.
 * This deliberately does not create catalog or customer demo data.
 */
class LocalPricingReferenceSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new LogicException('LocalPricingReferenceSeeder may only run in local or testing environments.');
        }

        $now = now();

        DB::table('currencies')->updateOrInsert(
            ['currency_code' => 'BDT'],
            [
                'currency_name' => 'Bangladeshi Taka',
                'currency_symbol' => '৳',
                'is_primary' => true,
                'currency_position' => 'left',
                'no_of_decimal' => 2,
                'thousand_separator' => ',',
                'decimal_separator' => '.',
                'created_at' => $now,
                'updated_at' => $now,
                'deleted_at' => null,
            ],
        );

        DB::table('countries')->updateOrInsert(
            ['code' => 'BD'],
            [
                'name' => 'Bangladesh',
                'dial_code' => 880,
                'currency_name' => 'Bangladeshi Taka',
                'symbol' => '৳',
                'currency_code' => 'BDT',
                'status' => 1,
                'created_at' => $now,
                'updated_at' => $now,
                'deleted_at' => null,
            ],
        );
    }
}
