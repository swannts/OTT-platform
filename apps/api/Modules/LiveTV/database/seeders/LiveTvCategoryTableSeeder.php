<?php

namespace Modules\LiveTV\database\seeders;

use Illuminate\Database\Seeder;

/** Compatibility entry point for the related local Live TV fixture. */
class LiveTvCategoryTableSeeder extends Seeder
{
    use \Database\Seeders\Concerns\LocalOnlySeeder;

    public function run(): void
    {
        $this->ensureLocalOrTestingEnvironment();
        $this->call(\Database\Seeders\LocalDemoLiveTvSeeder::class);
    }
}
