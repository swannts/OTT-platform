<?php

namespace Modules\Entertainment\database\seeders;

use Illuminate\Database\Seeder;

/** Retired: no playable local media/session exists for valid continue-watching progress. */
class ContinueWatchTableSeeder extends Seeder
{
    use \Database\Seeders\Concerns\LocalOnlySeeder;

    public function run(): void
    {
        $this->ensureLocalOrTestingEnvironment();
        throw new \LogicException('This fixture was retired because progress data requires a real playback session tied to available media.');
    }
}
