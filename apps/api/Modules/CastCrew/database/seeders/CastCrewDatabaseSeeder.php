<?php

namespace Modules\CastCrew\database\seeders;

use Illuminate\Database\Seeder;

/** Compatibility entry point; demo cast/crew is linked through resolved catalog IDs. */
class CastCrewDatabaseSeeder extends Seeder
{
    use \Database\Seeders\Concerns\LocalOnlySeeder;

    public function run(): void
    {
        $this->ensureLocalOrTestingEnvironment();
        $this->call(\Database\Seeders\LocalDemoCatalogSeeder::class);
    }
}
