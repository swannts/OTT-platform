<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RbacFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminPayPerViewOperationsTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacFoundationSeeder::class);
    }

    public function test_operations_page_lists_configured_catalog_offers_and_active_entitlement_counts(): void
    {
        $now = now('UTC');
        $seriesId = (string) Str::uuid7();
        $episodeId = (string) Str::uuid7();
        $movieId = (string) Str::uuid7();
        DB::table('entertainments')->insert([
            ['id' => $seriesId, 'name' => 'PPV Test Series', 'type' => 'tvshow', 'movie_access' => 'free', 'status' => 1, 'created_at' => $now, 'updated_at' => $now],
            ['id' => $movieId, 'name' => 'PPV Test Movie', 'type' => 'movie', 'movie_access' => 'pay-per-view', 'price' => 99, 'purchase_type' => 'rental', 'available_for' => 30, 'access_duration' => 7, 'status' => 1, 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('episodes')->insert([
            'id' => $episodeId, 'name' => 'PPV Test Episode', 'entertainment_id' => $seriesId, 'access' => 'pay-per-view',
            'price' => 20, 'purchase_type' => 'onetime', 'available_for' => 30, 'status' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $customer = User::factory()->create();
        DB::table('pay_per_views')->insert([
            'user_id' => $customer->id, 'movie_id' => $movieId, 'type' => 'movie', 'content_price' => 99,
            'price' => 99, 'view_expiry_date' => $now->copy()->addDays(2), 'access_duration' => 7,
            'available_for' => 30, 'created_at' => $now, 'updated_at' => $now,
        ]);

        $admin = User::factory()->create();
        $admin->assignRole('subscription_manager');
        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/ppv/operations?content_type=movie')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.title', 'PPV Test Movie')
            ->assertJsonPath('data.0.active_access', 1)->assertJsonPath('data.0.total_access', 1)
            ->assertJsonPath('data.0.available_for', 30);

        $this->getJson('/api/admin/ppv/operations?content_type=episode')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.series_title', 'PPV Test Series');
    }

    public function test_ppv_operations_requires_its_dedicated_permission(): void
    {
        $supportAgent = User::factory()->create();
        $supportAgent->assignRole('customer_support');
        $this->actingAs($supportAgent, 'sanctum')->getJson('/api/admin/ppv/operations')->assertForbidden();
    }
}
