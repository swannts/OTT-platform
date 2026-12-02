<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Adds repeatable search-history examples linked to the local demo catalog. */
class UserSearchHistoriesSeeder extends Seeder
{
    use \Database\Seeders\Concerns\LocalOnlySeeder;

    public function run(): void
    {
        $this->ensureLocalOrTestingEnvironment();

        $fixtures = [
            ['email' => 'demo.subscriber@example.test', 'profile' => 'Amina', 'slug' => 'demo-sacred-sanctuary'],
            ['email' => 'demo.subscriber@example.test', 'profile' => 'Amina', 'slug' => 'demo-islamic-golden-age'],
        ];

        foreach ($fixtures as $fixture) {
            $userId = DB::table('users')->where('email', $fixture['email'])->value('id');
            $content = DB::table('entertainments')->where('slug', $fixture['slug'])->first(['id', 'name', 'type']);
            if ($userId === null || $content === null) {
                continue;
            }

            $profileId = DB::table('user_multi_profiles')
                ->where('user_id', $userId)
                ->where('name', $fixture['profile'])
                ->value('id');
            if ($profileId === null) {
                continue;
            }

            DB::table('user_search_histories')->updateOrInsert(
                ['user_id' => $userId, 'profile_id' => $profileId, 'search_id' => $content->id, 'type' => $content->type],
                ['search_query' => $content->name, 'created_at' => now(), 'updated_at' => now()],
            );
        }
    }
}
