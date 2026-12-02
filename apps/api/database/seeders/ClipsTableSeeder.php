<?php

namespace Database\Seeders;

use App\Models\Clip;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Adds local clips only when their referenced demo catalog entries exist. */
class ClipsTableSeeder extends Seeder
{
    use \Database\Seeders\Concerns\LocalOnlySeeder;

    public function run(): void
    {
        $this->ensureLocalOrTestingEnvironment();

        $fixtures = [
            ['slug' => 'demo-sacred-sanctuary', 'title' => 'Demo clip: The Sacred Sanctuary', 'url' => 'https://youtu.be/WI7ePVquOtk'],
            ['slug' => 'demo-islamic-golden-age', 'title' => 'Demo clip: The Islamic Golden Age', 'url' => 'https://youtu.be/7cPMriE8fKU'],
        ];

        foreach ($fixtures as $fixture) {
            $content = DB::table('entertainments')->where('slug', $fixture['slug'])->first(['id', 'poster_url', 'poster_tv_url']);
            if ($content === null) {
                continue;
            }

            $clip = Clip::withTrashed()->firstOrNew(['title' => $fixture['title']]);
            $clip->content_id = (string) $content->id;
            $clip->content_type = 'movie';
            $clip->type = 'YouTube';
            $clip->url = $fixture['url'];
            $clip->poster_url = $content->poster_url;
            $clip->tv_poster_url = $content->poster_tv_url;
            $clip->deleted_at = null;
            $clip->save();
        }
    }
}
