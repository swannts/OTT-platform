<?php

namespace Modules\Video\database\seeders;

use Illuminate\Database\Seeder;

/** Compatibility entry point for draft local video metadata. */
class VideoDatabaseSeeder extends Seeder
{
    use \Database\Seeders\Concerns\LocalOnlySeeder;

    public function run(): void
    {
        $this->ensureLocalOrTestingEnvironment();
        $this->call(\Database\Seeders\LocalDemoCatalogSeeder::class);
    }
}
