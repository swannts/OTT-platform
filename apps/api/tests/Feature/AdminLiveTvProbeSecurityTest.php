<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RbacFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminLiveTvProbeSecurityTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacFoundationSeeder::class);
    }

    public function test_probe_rejects_private_stream_addresses_before_network_access_and_audits_rejection(): void
    {
        $operator = User::factory()->create();
        $operator->assignRole('technical_operations_admin');
        $channelId = (string) Str::uuid7();
        DB::table('live_tv_channel')->insert([
            'id' => $channelId, 'name' => 'Private test channel', 'slug' => 'private-test-channel',
            'status' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('live_tv_stream_content_mapping')->insert([
            'id' => (string) Str::uuid7(), 'tv_channel_id' => $channelId,
            'type' => 't_url', 'stream_type' => 'HLS', 'server_url' => 'http://127.0.0.1/internal.m3u8',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        Http::fake();

        $this->actingAs($operator, 'sanctum')->postJson("/api/admin/live-tv/operations/channels/{$channelId}/probe")
            ->assertStatus(422);
        Http::assertNothingSent();
        $this->assertDatabaseHas('admin_audit_logs', [
            'actor_id' => $operator->id,
            'action' => 'livetv.channel.probe_rejected',
            'resource_id' => $channelId,
            'outcome' => 'failure',
        ]);
    }
}
