<?php

namespace Modules\Entertainment\database\seeders;

use Illuminate\Database\Seeder;

/** Compatibility entry point for the relational local demo catalog. */
class EntertainmentDatabaseSeeder extends Seeder
{
    use \Database\Seeders\Concerns\LocalOnlySeeder;

    public function run(): void
    {
        $this->ensureLocalOrTestingEnvironment();
        $this->call(\Database\Seeders\LocalDemoCatalogSeeder::class);
    }
}
