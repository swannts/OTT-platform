<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RbacFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Modules\Genres\Models\Genres;
use Tests\TestCase;

class AdminVideoCatalogGenresTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacFoundationSeeder::class);
    }

    public function test_admin_can_assign_and_retrieve_islamic_topics_for_a_video(): void
    {
        $editor = User::factory()->create();
        $editor->assignRole('content_editor');
        $genre = Genres::query()->create([
            'name' => 'Tafsir & Qur’anic Studies',
            'name_bn' => 'তাফসির ও কুরআন শিক্ষা',
            'slug' => 'test-tafsir-'.Str::lower(Str::random(8)),
            'status' => true,
        ]);

        $created = $this->actingAs($editor, 'sanctum')->postJson('/api/admin/videos', [
            'name' => 'Tafsir lesson',
            'access' => 'free',
            'genre_ids' => [(string) $genre->getKey()],
        ])->assertCreated()
            ->assertJsonPath('data.genres.0.id', (string) $genre->getKey())
            ->assertJsonPath('data.genres.0.name_bn', 'তাফসির ও কুরআন শিক্ষা');

        $videoId = $created->json('data.id');
        $this->assertDatabaseHas('video_genre_mapping', [
            'video_id' => $videoId,
            'genre_id' => $genre->getKey(),
        ]);

        $this->getJson('/api/admin/videos?per_page=100')
            ->assertOk()
            ->assertJsonPath('data.0.genres.0.id', (string) $genre->getKey());
    }
}
