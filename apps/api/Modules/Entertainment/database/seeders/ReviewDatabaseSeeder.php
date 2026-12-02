<?php

namespace Modules\Entertainment\database\seeders;

use Illuminate\Database\Seeder;

/** Compatibility entry point for demo reviews linked to real accounts and catalog items. */
class ReviewDatabaseSeeder extends Seeder
{
    use \Database\Seeders\Concerns\LocalOnlySeeder;

    public function run(): void
    {
        $this->ensureLocalOrTestingEnvironment();
        $this->call(\Database\Seeders\LocalDemoDataSeeder::class);
    }
}

