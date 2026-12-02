<?php

namespace Modules\Subscriptions\database\seeders;

use Illuminate\Database\Seeder;

/** Compatibility entry point for transactions linked to the local demo subscription. */
class SubscriptionsTransactionsTableSeeder extends Seeder
{
    use \Database\Seeders\Concerns\LocalOnlySeeder;

    public function run(): void
    {
        $this->ensureLocalOrTestingEnvironment();
        $this->call(\Database\Seeders\LocalDemoDataSeeder::class);
    }
}
