<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RbacFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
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
