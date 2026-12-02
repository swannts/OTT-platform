<?php

namespace Modules\Episode\database\seeders;

use Illuminate\Database\Seeder;

/** Compatibility entry point; episodes are seeded with their UUID series/season. */
class EpisodeDatabaseSeeder extends Seeder
{
    use \Database\Seeders\Concerns\LocalOnlySeeder;

    public function run(): void
    {
        $this->ensureLocalOrTestingEnvironment();
        $this->call(\Database\Seeders\LocalDemoCatalogSeeder::class);
    }
}
