<?php

namespace Modules\Entertainment\database\seeders;

use Illuminate\Database\Seeder;

/** Compatibility entry point for demo likes linked to real catalog/profile IDs. */
class LikesTableSeeder extends Seeder
{
    use \Database\Seeders\Concerns\LocalOnlySeeder;

    public function run(): void
    {
        $this->ensureLocalOrTestingEnvironment();
        $this->call(\Database\Seeders\LocalDemoDataSeeder::class);
    }
}
