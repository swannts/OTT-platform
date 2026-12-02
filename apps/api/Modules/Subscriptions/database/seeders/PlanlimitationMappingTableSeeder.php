<?php

namespace Modules\Subscriptions\database\seeders;

use Illuminate\Database\Seeder;

/** Compatibility entry point; plan limitation links use resolved demo IDs. */
class PlanlimitationMappingTableSeeder extends Seeder
{
    use \Database\Seeders\Concerns\LocalOnlySeeder;

    public function run(): void
    {
        $this->ensureLocalOrTestingEnvironment();
        $this->call(\Database\Seeders\LocalDemoDataSeeder::class);
    }
}
