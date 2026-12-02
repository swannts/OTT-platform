<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** Creates bilingual, clearly labeled series cards for local UI development. */
class LocalDemoTvShowsSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Local TV-show demo data can only be seeded in local or testing environments.');
        }

        $now = now();
        $adminId = DB::table('users')->where('email', 'admin@swann.com')->value('id');
        $genres = [
            [
                'slug' => 'demo-seerah-prophets',
                'name' => 'Demo: Seerah & Prophets',
                'name_bn' => 'ডেমো: সীরাত ও নবীগণ',
            ],
            [
                'slug' => 'demo-quran-reflection',
                'name' => 'Demo: Quran & Reflection',
                'name_bn' => 'ডেমো: কুরআন ও আত্মচিন্তা',
            ],
            [
                'slug' => 'demo-islamic-history',
                'name' => 'Demo: Islamic History',
                'name_bn' => 'ডেমো: ইসলামের ইতিহাস',
            ],
            [
                'slug' => 'demo-faith-family',
                'name' => 'Demo: Faith & Family',
                'name_bn' => 'ডেমো: ঈমান ও পরিবার',
            ],
        ];

        $genreIds = [];
        foreach ($genres as $genre) {
            $existing = DB::table('genres')->where('slug', $genre['slug'])->first();
            $genreId = $existing->id ?? (string) Str::uuid7();
            DB::table('genres')->updateOrInsert(
                ['slug' => $genre['slug']],
                [
                    'id' => $genreId,
                    'name' => $genre['name'],
                    'name_bn' => $genre['name_bn'],
                    'description' => 'Clearly labeled sample genre for local development.',
                    'description_bn' => 'স্থানীয় উন্নয়নের জন্য স্পষ্টভাবে চিহ্নিত নমুনা বিভাগ।',
                    'status' => 1,
                    'created_at' => $existing->created_at ?? $now,
                    'updated_at' => $now,
                ],
            );
            $genreIds[$genre['slug']] = $genreId;
        }

        $shows = [
            [
                'slug' => 'demo-prophetic-chronicles',
                'name' => 'Demo: Prophetic Chronicles',
                'name_bn' => 'ডেমো: নবীদের জীবন থেকে শিক্ষা',
                'description' => 'Sample series metadata about lessons of patience, mercy, and trust. No playable video is included.',
                'description_bn' => 'ধৈর্য, দয়া ও আল্লাহর ওপর ভরসার শিক্ষা নিয়ে নমুনা সিরিজের তথ্য। এতে চালানোর মতো ভিডিও নেই।',
                'poster' => 'https://images.unsplash.com/photo-1519817650390-64a93db51149?auto=format&fit=crop&w=1200&q=85',
                'genre' => 'demo-seerah-prophets',
                'rating' => '8.6',
                'episodes' => [
                    ['name' => 'Demo: The First Revelation', 'name_bn' => 'ডেমো: প্রথম ওহি', 'description' => 'A sample chapter about the first revelation. No playable media is attached.', 'description_bn' => 'প্রথম ওহি নিয়ে নমুনা অধ্যায়। চালানোর মতো কোনো মিডিয়া যুক্ত নেই।'],
                    ['name' => 'Demo: A Message of Mercy', 'name_bn' => 'ডেমো: দয়ার বার্তা', 'description' => 'A sample chapter about mercy and patience. No playable media is attached.', 'description_bn' => 'দয়া ও ধৈর্য নিয়ে নমুনা অধ্যায়। চালানোর মতো কোনো মিডিয়া যুক্ত নেই।'],
                ],
            ],
            [
                'slug' => 'demo-quran-and-reflection-series',
                'name' => 'Demo: Quran & Reflection',
                'name_bn' => 'ডেমো: কুরআনের আলো — জীবনপথের নির্দেশনা',
                'description' => 'Sample series metadata about reflecting on Quranic guidance in everyday life. No playable video is included.',
                'description_bn' => 'দৈনন্দিন জীবনে কুরআনের নির্দেশনা নিয়ে ভাবনার নমুনা সিরিজ। এতে চালানোর মতো ভিডিও নেই।',
                'poster' => 'https://images.unsplash.com/photo-1584551246679-0daf3d275d0f?auto=format&fit=crop&w=1200&q=85',
                'genre' => 'demo-quran-reflection',
                'rating' => '8.9',
                'episodes' => [
                    ['name' => 'Demo: Guidance for Every Day', 'name_bn' => 'ডেমো: প্রতিদিনের পথনির্দেশ', 'description' => 'A sample chapter about finding guidance in everyday life. No playable media is attached.', 'description_bn' => 'দৈনন্দিন জীবনে পথনির্দেশ খোঁজার নমুনা অধ্যায়। চালানোর মতো কোনো মিডিয়া যুক্ত নেই।'],
                    ['name' => 'Demo: Reflection and Gratitude', 'name_bn' => 'ডেমো: চিন্তা ও কৃতজ্ঞতা', 'description' => 'A sample chapter about reflection and gratitude. No playable media is attached.', 'description_bn' => 'চিন্তা ও কৃতজ্ঞতা নিয়ে নমুনা অধ্যায়। চালানোর মতো কোনো মিডিয়া যুক্ত নেই।'],
                ],
            ],
            [
                'slug' => 'demo-footprints-of-history',
                'name' => 'Demo: Footprints of History',
                'name_bn' => 'ডেমো: ইতিহাসের পাতায় মুসলিম সভ্যতা',
                'description' => 'Sample series metadata about scholarship, architecture, and cultural heritage. No playable video is included.',
                'description_bn' => 'জ্ঞানচর্চা, স্থাপত্য ও সাংস্কৃতিক ঐতিহ্য নিয়ে নমুনা সিরিজের তথ্য। এতে চালানোর মতো ভিডিও নেই।',
                'poster' => 'https://images.unsplash.com/photo-1512632578888-169bbbc64f33?auto=format&fit=crop&w=1200&q=85',
                'genre' => 'demo-islamic-history',
                'rating' => '8.7',
                'episodes' => [
                    ['name' => 'Demo: Centers of Learning', 'name_bn' => 'ডেমো: জ্ঞানচর্চার কেন্দ্র', 'description' => 'A sample chapter about historic centers of learning. No playable media is attached.', 'description_bn' => 'ইতিহাসের জ্ঞানচর্চার কেন্দ্র নিয়ে নমুনা অধ্যায়। চালানোর মতো কোনো মিডিয়া যুক্ত নেই।'],
                    ['name' => 'Demo: Art and Architecture', 'name_bn' => 'ডেমো: শিল্প ও স্থাপত্য', 'description' => 'A sample chapter about art and architecture. No playable media is attached.', 'description_bn' => 'শিল্প ও স্থাপত্য নিয়ে নমুনা অধ্যায়। চালানোর মতো কোনো মিডিয়া যুক্ত নেই।'],
                ],
            ],
            [
                'slug' => 'demo-ramadan-reflections-series',
                'name' => 'Demo: Ramadan Reflections',
                'name_bn' => 'ডেমো: রমজানের শিক্ষা ও আত্মশুদ্ধি',
                'description' => 'Sample series metadata on generosity, worship, and spiritual renewal. No playable video is included.',
                'description_bn' => 'দানশীলতা, ইবাদত ও আত্মশুদ্ধি নিয়ে নমুনা সিরিজের তথ্য। এতে চালানোর মতো ভিডিও নেই।',
                'poster' => 'https://images.unsplash.com/photo-1533038590840-1cde6e668a91?auto=format&fit=crop&w=1200&q=85',
                'genre' => 'demo-faith-family',
                'rating' => '8.4',
                'episodes' => [
                    ['name' => 'Demo: Preparing the Heart', 'name_bn' => 'ডেমো: হৃদয়ের প্রস্তুতি', 'description' => 'A sample chapter about worship and renewal. No playable media is attached.', 'description_bn' => 'ইবাদত ও আত্মশুদ্ধি নিয়ে নমুনা অধ্যায়। চালানোর মতো কোনো মিডিয়া যুক্ত নেই।'],
                    ['name' => 'Demo: Generosity at Home', 'name_bn' => 'ডেমো: ঘরে উদারতা', 'description' => 'A sample chapter about generosity and family. No playable media is attached.', 'description_bn' => 'উদারতা ও পরিবার নিয়ে নমুনা অধ্যায়। চালানোর মতো কোনো মিডিয়া যুক্ত নেই।'],
                ],
            ],
            [
                'slug' => 'demo-lessons-in-kindness-series',
                'name' => 'Demo: Lessons in Kindness',
                'name_bn' => 'ডেমো: পরিবারে দয়া ও উত্তম চরিত্র',
                'description' => 'Sample family-friendly series metadata about kindness, honesty, and respect. No playable video is included.',
                'description_bn' => 'দয়া, সততা ও সম্মান নিয়ে পরিবারবান্ধব নমুনা সিরিজ। এতে চালানোর মতো ভিডিও নেই।',
                'poster' => 'https://images.unsplash.com/photo-1511895426328-dc8714191300?auto=format&fit=crop&w=1200&q=85',
                'genre' => 'demo-faith-family',
                'rating' => '8.5',
                'episodes' => [
                    ['name' => 'Demo: A Kind Word', 'name_bn' => 'ডেমো: একটি সুন্দর কথা', 'description' => 'A sample episode about speaking kindly and listening with care. No playable media is attached.', 'description_bn' => 'সুন্দরভাবে কথা বলা ও মনোযোগ দিয়ে শোনার নমুনা পর্ব। চালানোর মতো কোনো মিডিয়া যুক্ত নেই।'],
                    ['name' => 'Demo: Sharing at Home', 'name_bn' => 'ডেমো: ঘরে ভাগাভাগি', 'description' => 'A sample episode about generosity and helping family. No playable media is attached.', 'description_bn' => 'উদারতা ও পরিবারকে সাহায্য করার নমুনা পর্ব। চালানোর মতো কোনো মিডিয়া যুক্ত নেই।'],
                ],
            ],
            [
                'slug' => 'demo-stories-of-the-prophets-series',
                'name' => 'Demo: Stories of the Prophets',
                'name_bn' => 'ডেমো: নবীদের অনুপ্রেরণামূলক কাহিনি',
                'description' => 'Sample series metadata about lessons of faith, courage, and compassion. No playable video is included.',
                'description_bn' => 'ঈমান, সাহস ও সহমর্মিতার শিক্ষা নিয়ে নমুনা সিরিজের তথ্য। এতে চালানোর মতো ভিডিও নেই।',
                'poster' => 'https://images.unsplash.com/photo-1564769625905-50e93615e769?auto=format&fit=crop&w=1200&q=85',
                'genre' => 'demo-seerah-prophets',
                'rating' => '8.8',
                'episodes' => [
                    ['name' => 'Demo: Faith in Difficult Times', 'name_bn' => 'ডেমো: কঠিন সময়ে ঈমান', 'description' => 'A sample chapter about faith and courage. No playable media is attached.', 'description_bn' => 'ঈমান ও সাহস নিয়ে নমুনা অধ্যায়। চালানোর মতো কোনো মিডিয়া যুক্ত নেই।'],
                    ['name' => 'Demo: Lessons of Compassion', 'name_bn' => 'ডেমো: সহমর্মিতার শিক্ষা', 'description' => 'A sample chapter about compassion and character. No playable media is attached.', 'description_bn' => 'সহমর্মিতা ও উত্তম চরিত্র নিয়ে নমুনা অধ্যায়। চালানোর মতো কোনো মিডিয়া যুক্ত নেই।'],
                ],
            ],
        ];

        foreach ($shows as $show) {
            $existing = DB::table('entertainments')->where('slug', $show['slug'])->first();
            $showId = $existing->id ?? (string) Str::uuid7();
            DB::table('entertainments')->updateOrInsert(
                ['slug' => $show['slug']],
                [
                    'id' => $showId,
                    'name' => $show['name'],
                    'name_bn' => $show['name_bn'],
                    'type' => 'tvshow',
                    'description' => $show['description'],
                    'description_bn' => $show['description_bn'],
                    'short_description' => $show['description'],
                    'poster_url' => $show['poster'],
                    'thumbnail_url' => $show['poster'],
                    'poster_tv_url' => $show['poster'],
                    'movie_access' => 'free',
                    'language' => 'Bangla',
                    'IMDb_rating' => $show['rating'],
                    'content_rating' => 'family',
                    'duration' => 'Series',
                    'release_date' => $now->toDateString(),
                    'is_restricted' => 0,
                    'status' => 1,
                    'created_by' => $existing->created_by ?? $adminId,
                    'updated_by' => $adminId,
                    'created_at' => $existing->created_at ?? $now,
                    'updated_at' => $now,
                    'deleted_at' => null,
                ],
            );

            $this->seedDemoSeasonAndEpisodes($show, $showId, $adminId, $now);

            $genreId = $genreIds[$show['genre']];
            $mapping = DB::table('entertainment_gener_mapping')
                ->where('entertainment_id', $showId)
                ->where('genre_id', $genreId)
                ->first();

            if (! $mapping) {
                DB::table('entertainment_gener_mapping')->insert([
                    'id' => (string) Str::uuid7(),
                    'entertainment_id' => $showId,
                    'genre_id' => $genreId,
                    'created_by' => $adminId,
                    'updated_by' => $adminId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } elseif ($mapping->deleted_at !== null) {
                DB::table('entertainment_gener_mapping')->where('id', $mapping->id)->update([
                    'deleted_at' => null,
                    'updated_at' => $now,
                ]);
            }
        }

        $kindnessShowId = DB::table('entertainments')->where('slug', 'demo-lessons-in-kindness-series')->value('id');
        if ($kindnessShowId) $this->seedKindnessReview($kindnessShowId, $now);
    }

    private function seedDemoSeasonAndEpisodes(array $show, string $showId, ?string $adminId, $now): void
    {
        $slugBase = preg_replace('/-series$/', '', $show['slug']);
        $seasonSlug = $slugBase.'-season-1';
        $existingSeason = DB::table('seasons')->where('slug', $seasonSlug)->first();
        if ($existingSeason && (string) $existingSeason->entertainment_id !== $showId) {
            throw new RuntimeException("The local demo season {$seasonSlug} is linked to a different show.");
        }

        $seasonId = $existingSeason->id ?? (string) Str::uuid7();
        $seasonData = [
            'name' => 'Demo Season 1', 'season_number' => 1, 'season_index' => 1,
            'entertainment_id' => $showId, 'poster_url' => $show['poster'],
            'short_description' => 'Sample season metadata for local page testing.',
            'description' => 'A clearly labeled demo season. Its episodes are metadata samples without playable media.',
            'access' => 'free', 'status' => 1, 'updated_by' => $adminId,
            'updated_at' => $now, 'deleted_at' => null,
        ];
        if ($existingSeason) {
            DB::table('seasons')->where('id', $seasonId)->update($seasonData);
        } else {
            DB::table('seasons')->insert($seasonData + [
                'id' => $seasonId, 'slug' => $seasonSlug, 'created_by' => $adminId, 'created_at' => $now,
            ]);
        }

        foreach ($show['episodes'] as $index => $episode) {
            $number = $index + 1;
            $episodeSlug = $slugBase.'-episode-'.$number;
            $existingEpisode = DB::table('episodes')->where('slug', $episodeSlug)->first();
            if ($existingEpisode && ((string) $existingEpisode->entertainment_id !== $showId || (string) $existingEpisode->season_id !== $seasonId)) {
                throw new RuntimeException("The local demo episode {$episodeSlug} is linked to a different parent.");
            }

            $episodeData = [
                'name' => $episode['name'], 'name_bn' => $episode['name_bn'], 'season_id' => $seasonId,
                'entertainment_id' => $showId, 'episode_number' => $number, 'tmdb_season' => 1,
                'duration' => null, 'description' => $episode['description'], 'description_bn' => $episode['description_bn'],
                'short_desc' => $episode['description'], 'poster_url' => $show['poster'], 'access' => 'free',
                'status' => 1, 'is_restricted' => 0, 'updated_by' => $adminId,
                'updated_at' => $now, 'deleted_at' => null,
            ];
            if ($existingEpisode) {
                DB::table('episodes')->where('id', $existingEpisode->id)->update($episodeData);
            } else {
                DB::table('episodes')->insert($episodeData + [
                    'id' => (string) Str::uuid7(), 'slug' => $episodeSlug, 'created_by' => $adminId, 'created_at' => $now,
                ]);
            }
        }
    }

    private function seedKindnessReview(string $showId, $now): void
    {
        $userId = DB::table('users')->where('email', 'demo.subscriber@example.test')->value('id');
        if (! $userId || DB::table('reviews')->where('entertainment_id', $showId)->where('user_id', $userId)->exists()) {
            return;
        }

        DB::table('reviews')->insert([
            'entertainment_id' => $showId,
            'user_id' => $userId,
            'rating' => 5,
            'review' => 'Demo review: a warm family story with a thoughtful message about kindness.',
            'created_by' => $userId,
            'updated_by' => $userId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
