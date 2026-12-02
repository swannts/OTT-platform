<?php

namespace Modules\Season\database\seeders;

use Illuminate\Database\Seeder;

/** Compatibility entry point; seasons are seeded with their UUID parent series. */
class SeasonDatabaseSeeder extends Seeder
{
    use \Database\Seeders\Concerns\LocalOnlySeeder;

    public function run(): void
    {
        $this->ensureLocalOrTestingEnvironment();
        $this->call(\Database\Seeders\LocalDemoCatalogSeeder::class);
    }
}
