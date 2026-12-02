<?php

namespace Modules\Entertainment\database\seeders;

use Illuminate\Database\Seeder;

/** Compatibility entry point for demo views linked to real catalog/profile IDs. */
class EntertainmentViewsTableSeeder extends Seeder
{
    use \Database\Seeders\Concerns\LocalOnlySeeder;

    public function run(): void
    {
        $this->ensureLocalOrTestingEnvironment();
        $this->call(\Database\Seeders\LocalDemoDataSeeder::class);
    }
}
