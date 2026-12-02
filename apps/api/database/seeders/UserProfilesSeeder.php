<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class UserProfilesSeeder extends Seeder

{
    use \Database\Seeders\Concerns\LocalOnlySeeder;
    public function run()
    {
        $this->ensureLocalOrTestingEnvironment();

        $fixtures = [
            'demo.subscriber@example.test' => ['about_self' => 'Local demo subscriber profile.', 'expert' => 'Community member'],
            'demo.customer@example.test' => ['about_self' => 'Local demo customer profile.', 'expert' => 'Community member'],
        ];

        foreach ($fixtures as $email => $profile) {
            $userId = User::query()->where('email', $email)->value('id');
            if ($userId === null) {
                continue;
            }

            DB::table('user_profiles')->updateOrInsert(
                ['user_id' => $userId],
                $profile + ['deleted_at' => null, 'created_at' => now(), 'updated_at' => now()],
            );
        }
    }
}
