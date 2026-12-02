<?php

namespace Modules\Subscriptions\database\seeders;

use Illuminate\Database\Seeder;

/** Compatibility entry point for relational local subscription fixtures. */
class SubscriptionsTableSeeder extends Seeder
{
    use \Database\Seeders\Concerns\LocalOnlySeeder;

    public function run(): void
    {
        $this->ensureLocalOrTestingEnvironment();
        $this->call(\Database\Seeders\LocalDemoDataSeeder::class);
    }
}
