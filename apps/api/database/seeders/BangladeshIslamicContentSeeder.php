<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use LogicException;

/** Retired: the former Bangladeshi replacement fixture used numeric content IDs. */
class BangladeshIslamicContentSeeder extends Seeder
{
    use \Database\Seeders\Concerns\LocalOnlySeeder;

    public function run(): void
    {
        $this->ensureLocalOrTestingEnvironment();

        throw new LogicException(
            'BangladeshIslamicContentSeeder was retired because it truncated the catalog and wrote numeric IDs '
            .'after catalog IDs changed to UUIDs. Use LocalDemoCatalogSeeder or curate imported content through the admin API.'
        );
    }
}
