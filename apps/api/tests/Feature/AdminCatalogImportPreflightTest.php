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
}
