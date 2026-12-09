<?php

namespace Tests\Feature;

use App\Models\User;
use App\Jobs\RunCatalogImportJob;
use App\Services\Content\CatalogImportOutcomeReporter;
use Database\Seeders\RbacFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminCatalogImportPreflightTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacFoundationSeeder::class);
    }

    public function test_invalid_catalog_import_is_rejected_before_dispatch_and_reports_validation_errors(): void
    {
        Queue::fake();
        $editor = User::factory()->create();
        $editor->assignRole('content_editor');
        $file = UploadedFile::fake()->createWithContent('invalid-genres.csv', "Unexpected,Columns\nvalue,other\n");

        $response = $this->actingAs($editor, 'sanctum')->post('/api/admin/catalog/import', [
            'entity_type' => 'genres',
            'file' => $file,
        ], ['Accept' => 'application/json']);

        $response->assertStatus(422)
            ->assertJsonPath('data.status', 'validation_failed')
            ->assertJsonStructure(['errors' => ['file']]);
        Queue::assertNothingPushed();
    }

    public function test_valid_catalog_import_creates_a_private_run_record_and_queues_the_tracked_job(): void
    {
        Queue::fake();
        Storage::fake('local');
        $editor = User::factory()->create();
        $editor->assignRole('content_editor');
        $response = $this->actingAs($editor, 'sanctum')->post('/api/admin/catalog/import', [
            'entity_type' => 'genres',
            'file' => UploadedFile::fake()->createWithContent('genres.csv', "Name,Description,Status,Image URL\nHistory,Stories,Active,https://example.test/history.jpg\n"),
        ], ['Accept' => 'application/json']);

        $response->assertAccepted()->assertJsonPath('data.status', 'queued')->assertJsonPath('data.file_name', 'genres.csv');
        $runId = $response->json('data.id');
        $this->assertDatabaseHas('catalog_import_runs', [
            'id' => $runId, 'requested_by' => $editor->id, 'entity_type' => 'genres', 'status' => 'queued',
        ]);
        Queue::assertPushed(RunCatalogImportJob::class, fn (RunCatalogImportJob $job): bool => $job->runId === $runId);

        $this->getJson('/api/admin/catalog/import-runs')->assertOk()
            ->assertJsonPath('data.0.id', $runId)
            ->assertJsonPath('data.0.total_rows', null)
            ->assertJsonMissingPath('data.0.file_path');
        $other = User::factory()->create();
        $other->assignRole('content_manager');
        $this->actingAs($other, 'sanctum')->getJson('/api/admin/catalog/import-runs')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_import_outcome_counts_are_written_only_by_the_current_processing_claim(): void
    {
        $editor = User::factory()->create();
        $claimToken = (string) Str::uuid7();
        $runId = (string) Str::uuid7();
        DB::table('catalog_import_runs')->insert([
            'id' => $runId, 'requested_by' => $editor->id, 'entity_type' => 'genres', 'source_filename' => 'genres.csv',
            'file_path' => 'imports/genres.csv', 'status' => 'processing', 'attempts' => 1, 'claim_token' => $claimToken,
            'queued_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $reporter = app(CatalogImportOutcomeReporter::class);
        $reporter->record($runId, (string) Str::uuid7(), 4, 3, 1);
        $this->assertDatabaseHas('catalog_import_runs', ['id' => $runId, 'total_rows' => null, 'successful_rows' => null, 'failed_rows' => null]);

        $reporter->record($runId, $claimToken, 4, 3, 1);
        $this->assertDatabaseHas('catalog_import_runs', ['id' => $runId, 'total_rows' => 4, 'successful_rows' => 3, 'failed_rows' => 1]);

        $this->actingAs($editor, 'sanctum')->getJson('/api/admin/catalog/import-runs')->assertOk()
            ->assertJsonPath('data.0.total_rows', 4)
            ->assertJsonPath('data.0.successful_rows', 3)
            ->assertJsonPath('data.0.failed_rows', 1);
    }

    public function test_failed_import_owner_can_request_one_audited_retry(): void
    {
        Queue::fake();
        Storage::fake('local');
        Storage::disk('local')->put('imports/failed-genres.csv', "Name,Description,Status,Image URL\nHistory,Stories,Active,https://example.test/history.jpg\n");
        $editor = User::factory()->create();
        $editor->assignRole('content_editor');
        $runId = (string) Str::uuid7();
        DB::table('catalog_import_runs')->insert([
            'id' => $runId, 'requested_by' => $editor->id, 'entity_type' => 'genres', 'source_filename' => 'failed-genres.csv',
            'file_path' => 'imports/failed-genres.csv', 'status' => 'failed', 'attempts' => 3, 'manual_retry_count' => 0,
            'error_code' => 'retry_limit_reached', 'queued_at' => now(), 'finished_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($editor, 'sanctum')->postJson("/api/admin/catalog/import-runs/{$runId}/retry", [
            'reason' => 'Transient database issue resolved by the operator.',
        ])->assertAccepted()->assertJsonPath('data.status', 'queued')->assertJsonPath('data.manual_retry_count', 1);
        $this->assertDatabaseHas('catalog_import_runs', ['id' => $runId, 'status' => 'queued', 'attempts' => 0, 'manual_retry_count' => 1]);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'catalog.bulk_import.retry_requested', 'resource_id' => $runId]);
        Queue::assertPushed(RunCatalogImportJob::class, fn (RunCatalogImportJob $job): bool => $job->runId === $runId);

        $this->postJson("/api/admin/catalog/import-runs/{$runId}/retry", ['reason' => 'Another retry attempt'])->assertStatus(409);
        $other = User::factory()->create();
        $other->assignRole('content_editor');
        $this->actingAs($other, 'sanctum')->postJson("/api/admin/catalog/import-runs/{$runId}/retry", [
            'reason' => 'Attempt another users import',
        ])->assertNotFound();
    }

    public function test_catalog_import_requires_create_permission_even_when_user_can_update(): void
    {
        Queue::fake();
        $editor = User::factory()->create();
        $editor->givePermissionTo('content.update');

        $response = $this->actingAs($editor, 'sanctum')->post('/api/admin/catalog/import', [
            'entity_type' => 'genres',
            'file' => UploadedFile::fake()->createWithContent('genres.csv', "Name,Description,Status,Image URL\nHistory,Stories,Active,https://example.test/history.jpg\n"),
        ], ['Accept' => 'application/json']);

        $response->assertForbidden();
        Queue::assertNothingPushed();
    }

    public function test_genre_import_preflight_checks_rows_beyond_the_old_sample_limit(): void
    {
        Queue::fake();
        $editor = User::factory()->create();
        $editor->assignRole('content_editor');
        $lines = ['Name,Description,Status,Image URL'];
        for ($row = 1; $row <= 110; $row++) {
            if ($row === 105) {
                $lines[] = 'Genre 105,A valid description,Active';
                continue;
            }
            $lines[] = implode(',', ["Genre {$row}", 'A valid description', 'Active', 'https://example.test/genre.jpg']);
        }

        $response = $this->actingAs($editor, 'sanctum')->post('/api/admin/catalog/import', [
            'entity_type' => 'genres',
            'file' => UploadedFile::fake()->createWithContent('many-genres.csv', implode("\n", $lines)),
        ], ['Accept' => 'application/json']);

        $response->assertStatus(422)
            ->assertJsonPath('data.status', 'validation_failed')
            ->assertJsonPath('data.invalid_rows', 1);
        $this->assertStringContainsString('Row 106:', json_encode($response->json('data.errors')));
        $this->assertStringContainsString('Expected 4 columns, received 3.', json_encode($response->json('data.errors')));
        Queue::assertNothingPushed();
    }
}
