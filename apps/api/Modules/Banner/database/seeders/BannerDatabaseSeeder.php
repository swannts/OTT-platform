<?php

namespace Modules\Banner\database\seeders;

use Illuminate\Database\Seeder;

/** Compatibility entry point; banners are seeded against demo catalog UUIDs. */
class BannerDatabaseSeeder extends Seeder
{
    use \Database\Seeders\Concerns\LocalOnlySeeder;

    public function run(): void
    {
        $this->ensureLocalOrTestingEnvironment();
        $this->call(\Database\Seeders\LocalDemoCatalogSeeder::class);
    }
}

