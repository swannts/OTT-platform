<?php

namespace Modules\LiveTV\database\seeders;

use Illuminate\Database\Seeder;

/** Compatibility entry point for the local channel and stream mapping. */
class LiveTvChannelTableSeeder extends Seeder
{
    use \Database\Seeders\Concerns\LocalOnlySeeder;

    public function run(): void
    {
        $this->ensureLocalOrTestingEnvironment();
        $this->call(\Database\Seeders\LocalDemoLiveTvSeeder::class);
    }
}
