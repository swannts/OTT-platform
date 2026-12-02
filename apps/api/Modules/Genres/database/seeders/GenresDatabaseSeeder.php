<?php

namespace Modules\Genres\database\seeders;

use Illuminate\Database\Seeder;

/** Compatibility entry point for the relational local demo catalog. */
class GenresDatabaseSeeder extends Seeder
{
    use \Database\Seeders\Concerns\LocalOnlySeeder;

    public function run(): void
    {
        $this->ensureLocalOrTestingEnvironment();
        $this->call(\Database\Seeders\LocalDemoCatalogSeeder::class);
    }
}
