<?php

namespace Modules\Subscriptions\database\seeders;

use Illuminate\Database\Seeder;

/** Compatibility entry point; limitations are created by the relational demo seeder. */
class PlanlimitationTableSeeder extends Seeder
{
    use \Database\Seeders\Concerns\LocalOnlySeeder;

    public function run(): void
    {
        $this->ensureLocalOrTestingEnvironment();
        $this->call(\Database\Seeders\LocalDemoDataSeeder::class);
    }
}
