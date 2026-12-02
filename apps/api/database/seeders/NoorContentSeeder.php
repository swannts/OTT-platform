<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use LogicException;

/** Retired: homepage fixtures must reference existing catalog IDs, not numeric placeholders. */
class NoorContentSeeder extends Seeder
{
    use \Database\Seeders\Concerns\LocalOnlySeeder;

    public function run(): void
    {
        $this->ensureLocalOrTestingEnvironment();

        throw new LogicException(
            'NoorContentSeeder was retired because it wrote numeric IDs for UUID catalog records and overwrote homepage curation. '
            .'Use LocalDemoCatalogSeeder for sample content and configure homepage rows/banners through admin.'
        );
    }
}
