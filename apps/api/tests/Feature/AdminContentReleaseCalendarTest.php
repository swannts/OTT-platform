<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RbacFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminContentReleaseCalendarTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacFoundationSeeder::class);
    }

    public function test_calendar_lists_real_catalog_records_across_content_types_and_filters_them_server_side(): void
    {
        $now = now();
        $seriesId = DB::table('entertainments')->insertGetId([
            'name' => 'Calendar Series', 'type' => 'tvshow', 'release_date' => '2026-12-12', 'status' => 0,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('episodes')->insert([
            'name' => 'Episode One', 'entertainment_id' => $seriesId, 'episode_number' => '1',
            'release_date' => '2026-12-14', 'status' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('videos')->insert([
            'name' => 'Calendar Short', 'type' => 'video', 'release_date' => '2026-12-13', 'status' => 0,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('entertainments')->insert([
            'name' => 'Outside Range', 'type' => 'movie', 'release_date' => '2027-01-02', 'status' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        $viewer = User::factory()->create();
        $viewer->assignRole('content_editor');
        $response = $this->actingAs($viewer, 'sanctum')->getJson('/api/admin/content/release-calendar?from=2026-12-10&to=2026-12-20&per_page=10')
            ->assertOk()->assertJsonPath('meta.total', 3);

        $this->assertEqualsCanonicalizing(['entertainment', 'episode', 'video'], collect($response->json('data'))->pluck('content_type')->all());
        $this->getJson('/api/admin/content/release-calendar?content_type=episode&publication=published')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.series_title', 'Calendar Series');
    }

    public function test_calendar_requires_catalog_view_permission(): void
    {
        $supportAgent = User::factory()->create();
        $supportAgent->assignRole('customer_support');
        $this->actingAs($supportAgent, 'sanctum')->getJson('/api/admin/content/release-calendar')->assertForbidden();
    }
}
