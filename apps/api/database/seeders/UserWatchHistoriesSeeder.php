<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Adds repeatable watch-history examples for the local demo accounts. */
class UserWatchHistoriesSeeder extends Seeder
{
    use \Database\Seeders\Concerns\LocalOnlySeeder;

    public function run(): void
    {
        $this->ensureLocalOrTestingEnvironment();

        $fixtures = [
            ['email' => 'demo.subscriber@example.test', 'profile' => 'Amina', 'slug' => 'demo-sacred-sanctuary', 'type' => 'movie'],
            ['email' => 'demo.subscriber@example.test', 'profile' => 'Amina', 'slug' => 'demo-islamic-golden-age', 'type' => 'movie'],
        ];

        foreach ($fixtures as $fixture) {
            $userId = DB::table('users')->where('email', $fixture['email'])->value('id');
            $contentId = DB::table('entertainments')->where('slug', $fixture['slug'])->value('id');
            if ($userId === null || $contentId === null) {
                continue;
            }

            $profileId = DB::table('user_multi_profiles')
                ->where('user_id', $userId)
                ->where('name', $fixture['profile'])
                ->value('id');
            if ($profileId === null) {
                continue;
            }

            DB::table('user_watch_histories')->updateOrInsert(
                [
                    'user_id' => $userId,
                    'profile_id' => $profileId,
                    'entertainment_id' => $contentId,
                    'entertainment_type' => $fixture['type'],
                ],
                ['created_by' => $userId, 'updated_by' => $userId, 'deleted_by' => null, 'deleted_at' => null, 'updated_at' => now(), 'created_at' => now()],
            );
        }
    }
}
