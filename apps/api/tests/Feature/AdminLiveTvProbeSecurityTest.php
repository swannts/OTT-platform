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

    public function test_probe_history_is_bounded_scoped_and_does_not_expose_stream_urls(): void
    {
        $operator = User::factory()->create(['first_name' => 'Live', 'last_name' => 'Operator']);
        $operator->assignRole('technical_operations_admin');
        $channelId = (string) Str::uuid7();
        $otherChannelId = (string) Str::uuid7();
        foreach ([$channelId, $otherChannelId] as $id) {
            DB::table('live_tv_channel')->insert([
                'id' => $id, 'name' => 'History test channel', 'slug' => 'history-'.substr($id, 0, 8),
                'status' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        DB::table('admin_audit_logs')->insert([
            [
                'actor_id' => $operator->id, 'action' => 'livetv.channel.probed',
                'resource_type' => \Modules\LiveTV\Models\LiveTvChannel::class, 'resource_id' => $channelId,
                'after_values' => json_encode(['reachable' => true, 'http_status' => 200, 'latency_ms' => 46, 'hls_manifest_detected' => true]),
                'outcome' => 'success', 'created_at' => now()->subMinute(),
            ],
            [
                'actor_id' => $operator->id, 'action' => 'livetv.channel.probe_rejected',
                'resource_type' => \Modules\LiveTV\Models\LiveTvChannel::class, 'resource_id' => $channelId,
                'after_values' => json_encode(['reason' => 'disallowed_address', 'server_url' => 'http://127.0.0.1/private.m3u8']),
                'outcome' => 'failure', 'created_at' => now(),
            ],
            [
                'actor_id' => $operator->id, 'action' => 'livetv.channel.probed',
                'resource_type' => \Modules\LiveTV\Models\LiveTvChannel::class, 'resource_id' => $otherChannelId,
                'after_values' => json_encode(['reachable' => true, 'http_status' => 200]),
                'outcome' => 'success', 'created_at' => now(),
            ],
        ]);

        $this->actingAs($operator, 'sanctum')
            ->getJson("/api/admin/live-tv/operations/channels/{$channelId}/probe-history?per_page=1")
            ->assertOk()
            ->assertJsonPath('data.0.result.reason', 'disallowed_address')
            ->assertJsonPath('data.0.checked_by', 'Live Operator')
            ->assertJsonPath('per_page', 1)
            ->assertJsonMissingPath('data.0.result.server_url');
    }
}
