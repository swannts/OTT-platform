<?php

namespace Modules\Subscriptions\database\seeders;

use Illuminate\Database\Seeder;
use LogicException;

/**
 * The former fixture invented paid gateway transactions and relied on numeric
 * IDs. PPV access must be created through the verified payment workflow instead.
 */
class PayPerViewSeeder extends Seeder
{
    use \Database\Seeders\Concerns\LocalOnlySeeder;

    public function run(): void
    {
        $this->ensureLocalOrTestingEnvironment();

        throw new LogicException(
            'The legacy PPV demo fixture was retired because it created unverified paid transactions. '
            .'Use the payment test helpers or a verified local payment flow to create PPV fixtures.'
        );
    }
}
