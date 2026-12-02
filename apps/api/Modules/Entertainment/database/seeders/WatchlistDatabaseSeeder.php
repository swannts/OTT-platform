<?php

namespace Modules\Entertainment\database\seeders;

use Illuminate\Database\Seeder;

/** Compatibility entry point for demo watchlists linked to real accounts and catalog items. */
class WatchlistDatabaseSeeder extends Seeder
{
    use \Database\Seeders\Concerns\LocalOnlySeeder;

    public function run(): void
    {
        $this->ensureLocalOrTestingEnvironment();
        $this->call(\Database\Seeders\LocalDemoDataSeeder::class);
    }
}
