<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class DemoCatalogAndMediaSeeder
{
    public function run(DemoContext $ctx, bool $skipMedia = false): void
    {
        $cfg = $ctx->profileConfig();
        $now = $ctx->asOfUtc;
        $creator = $ctx->entities['staff']['content_manager'];
        $reviewer = $ctx->entities['staff']['content_reviewer'];
        $mediaOp = $ctx->entities['staff']['media_operator'];

        $readyAssetIds = [];
        if (! $skipMedia) {
            // Seed representative media assets across lifecycle states
            $assetCount = max(10, min(60, (int) ($cfg['movies'] + $cfg['series'])));
            for ($i = 1; $i <= $assetCount; $i++) {
                $slug = "demo-asset-{$i}";
                $existingId = DB::table('media_assets')->where('original_name', "{$slug}.mp4")->value('id');
                $state = match (true) {
                    $i <= (int) ($assetCount * 0.75) => 'ready',
                    $i <= (int) ($assetCount * 0.85) => 'processing',
                    $i <= (int) ($assetCount * 0.93) => 'failed',
                    default => 'archived',
                };
                $qualityStatus = $state === 'ready' ? 'approved' : ($state === 'failed' ? 'rejected' : 'pending');

                $payload = [
                    'uploaded_by' => $mediaOp->getKey(),
                    'version' => 1,
                    'original_name' => "{$slug}.mp4",
                    'display_name' => "NOOR Fixture Asset #{$i}",
                    'category' => $i % 3 === 0 ? 'episode' : 'movie',
                    'disk' => 'local',
                    'source_path' => "demo/fixtures/{$slug}/source.mp4",
                    'rendition_path' => $state === 'ready' ? "demo/fixtures/{$slug}/master.m3u8" : null,
                    'mime_type' => 'video/mp4',
                    'extension' => 'mp4',
                    'size_bytes' => 52428800 + ($i * 1048576),
                    'sha256' => hash('sha256', "{$ctx->datasetId}:{$slug}"),
                    'status' => $state,
                    'upload_status' => 'completed',
                    'quality_status' => $qualityStatus,
                    'quality_reviewed_by' => $qualityStatus !== 'pending' ? $reviewer->getKey() : null,
                    'quality_reviewed_at' => $qualityStatus !== 'pending' ? $now->copy()->subDays(12)->toDateTimeString() : null,
                    'ready_at' => $state === 'ready' ? $now->copy()->subDays(14)->toDateTimeString() : null,
                    'failure_code' => $state === 'failed' ? 'FFMPEG_CODEC_ERR' : null,
                    'is_active_version' => 1,
                    'created_at' => $now->copy()->subDays(20)->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ];

                if ($existingId) {
                    DB::table('media_assets')->where('id', $existingId)->update($payload);
                    $assetId = (int) $existingId;
                } else {
                    $assetId = (int) DB::table('media_assets')->insertGetId($payload);
                    $ctx->track('media_assets', $assetId, 'media');
                }

                if ($state === 'ready') {
                    $readyAssetIds[] = $assetId;
                }

                // Connected transcode job
                $jobStatus = match ($state) {
                    'ready', 'archived' => 'completed',
                    'failed' => 'failed',
                    default => 'queued',
                };
                DB::table('media_processing_jobs')->updateOrInsert(
                    ['idempotency_key' => "demo-job:{$ctx->datasetId}:{$assetId}"],
                    [
                        'media_asset_id' => $assetId,
                        'type' => 'transcode',
                        'status' => $jobStatus,
                        'attempts' => $jobStatus === 'failed' ? 3 : 1,
                        'max_attempts' => 3,
                        'failure_code' => $jobStatus === 'failed' ? 'FFMPEG_CODEC_ERR' : null,
                        'failure_message' => $jobStatus === 'failed' ? 'Synthetic fixture transcode failure for recovery testing.' : null,
                        'stage' => $jobStatus === 'completed' ? 'packaged' : ($jobStatus === 'failed' ? 'transcode' : 'queued'),
                        'progress' => $jobStatus === 'completed' ? 100 : ($jobStatus === 'failed' ? 42 : 0),
                        'started_at' => $now->copy()->subDays(19)->toDateTimeString(),
                        'completed_at' => $jobStatus === 'completed' ? $now->copy()->subDays(19)->addMinutes(12)->toDateTimeString() : null,
                        'created_at' => $now->copy()->subDays(19)->toDateTimeString(),
                        'updated_at' => $now->toDateTimeString(),
                    ]
                );
            }
        }
        $ctx->entities['media_assets'] = $readyAssetIds;

        // 2. Islamic-oriented Fictional Movies
        $movieThemes = [
            ['Light of Cordoba', 'কর্দোবার আলো', 'Historical documentary on scholarship in Al-Andalus.'],
            ['Voyage of Ibn Battuta', 'ইবনে বতুতার সফর', 'Fictionalized travel documentary across the medieval world.'],
            ['Garden of Ethics', 'নৈতিকতার বাগান', 'Family-friendly drama on honesty and community care.'],
            ['Voices of Bengal', 'বাংলার কণ্ঠস্বর', 'Cultural heritage documentary from Bengal river towns.'],
            ['Little Lanterns', 'ছোট্ট প্রদীপ', 'Children educational animation teaching kindness and sharing.'],
            ['Echoes of Samarkand', 'সমরখন্দের প্রতিধ্বনি', 'Architecture and astronomy documentary series film.'],
        ];
        $movies = [];
        for ($i = 1; $i <= $cfg['movies']; $i++) {
            $theme = $movieThemes[($i - 1) % count($movieThemes)];
            $slug = "demo-movie-{$i}";
            $existingId = DB::table('entertainments')->where('slug', $slug)->value('id');
            $id = $existingId ?: $ctx->deterministicUuid("movie:{$i}");

            $isPublished = $i <= max(1, (int) ($cfg['movies'] * 0.85));
            $isPpv = $isPublished && ($i % 5 === 0);
            $isFree = $isPublished && ! $isPpv && ($i % 6 === 0);
            $releaseDaysAgo = ($i * 7) % max(14, $ctx->entities['days']);
            $releaseDate = $ctx->asOfDhaka->copy()->subDays($releaseDaysAgo)->toDateString();
            $assetId = $readyAssetIds !== [] ? $readyAssetIds[($i - 1) % count($readyAssetIds)] : null;
            $durationMin = 45 + (($i * 11) % 75);
            $durationStr = sprintf('%02d:%02d:00', intdiv($durationMin, 60), $durationMin % 60);

            DB::table('entertainments')->updateOrInsert(
                ['slug' => $slug],
                [
                    'id' => $id,
                    'name' => "{$theme[0]} #{$i}",
                    'name_bn' => "{$theme[1]} #{$i}",
                    'type' => 'movie',
                    'description' => "{$theme[2]} (Synthetic demonstration title #{$i}).",
                    'description_bn' => "নূর ইসলামিক সিনেমার পরীক্ষামূলক ক্যাটালগ #{$i}।",
                    'movie_access' => $isPpv ? 'pay-per-view' : ($isFree ? 'free' : 'paid'),
                    'plan_id' => (! $isPpv && ! $isFree)
                        ? DB::table('plan')->where('level', '>=', 1)->orderBy('level')->value('id')
                        : null,
                    'price' => $isPpv ? 149 : null,
                    'purchase_type' => $isPpv ? 'rental' : null,
                    'access_duration' => $isPpv ? 48 : null,
                    'duration' => $durationStr,
                    'release_date' => $releaseDate,
                    'language' => $i % 2 === 0 ? 'Bangla' : 'English',
                    'media_asset_id' => $isPublished ? $assetId : null,
                    'status' => $isPublished ? 1 : 0,
                    'created_by' => $creator->getKey(),
                    'updated_by' => $creator->getKey(),
                    'created_at' => $now->copy()->subDays($releaseDaysAgo + 5)->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]
            );
            if (! $existingId) {
                $ctx->track('entertainments', $id, $isPpv ? 'ppv_movie' : 'movie');
            }
            $movies[] = [
                'id' => $id,
                'slug' => $slug,
                'title' => "{$theme[0]} #{$i}",
                'is_published' => $isPublished,
                'is_ppv' => $isPpv,
                'price' => $isPpv ? 149 : 0,
                'release_date' => $releaseDate,
                'duration_seconds' => $durationMin * 60,
                'media_asset_id' => $assetId,
            ];

            // Editorial review submissions for first 12 movies plus all unpublished movies (approved, in_review, changes_requested, rejected)
            if ($i <= 12 || ! $isPublished) {
                $revStatus = match (true) {
                    $isPublished => 'approved',
                    $i % 3 === 0 => 'rejected',
                    $i % 2 === 0 => 'changes_requested',
                    default => 'in_review',
                };
                DB::table('admin_content_review_submissions')->updateOrInsert(
                    ['content_type' => 'movie', 'content_id' => $id, 'revision' => 1],
                    [
                        'revision_kind' => 'initial',
                        'status' => $revStatus,
                        'submitted_by' => $creator->getKey(),
                        'reviewed_by' => $revStatus !== 'in_review' ? $reviewer->getKey() : null,
                        'snapshot' => json_encode(['name' => "{$theme[0]} #{$i}", 'type' => 'movie']),
                        'snapshot_hash' => hash('sha256', "{$id}:1"),
                        'suitability_assessment' => json_encode(['family_friendly' => true, 'demo_fixture' => true]),
                        'submission_reason' => 'Scheduled catalog publication review.',
                        'review_note' => $revStatus === 'approved' ? 'Verified metadata & fixture media.' : ($revStatus === 'rejected' ? 'Metadata correction required.' : null),
                        'submitted_at' => $now->copy()->subDays($releaseDaysAgo + 3)->toDateTimeString(),
                        'reviewed_at' => $revStatus !== 'in_review' ? $now->copy()->subDays($releaseDaysAgo + 2)->toDateTimeString() : null,
                        'created_at' => $now->copy()->subDays($releaseDaysAgo + 3)->toDateTimeString(),
                        'updated_at' => $now->toDateTimeString(),
                    ]
                );
            }
        }
        $ctx->entities['movies'] = $movies;

        // 3. Series, Seasons & Sequential Episodes
        $seriesList = [];
        $episodeList = [];
        $seasonsPerSeries = max(1, (int) ceil($cfg['seasons'] / max(1, $cfg['series'])));
        for ($s = 1; $s <= $cfg['series']; $s++) {
            $slug = "demo-series-{$s}";
            $seriesId = DB::table('entertainments')->where('slug', $slug)->value('id') ?: $ctx->deterministicUuid("series:{$s}");
            $releaseDate = $ctx->asOfDhaka->copy()->subDays(min($ctx->entities['days'], 20 + $s * 10))->toDateString();

            DB::table('entertainments')->updateOrInsert(
                ['slug' => $slug],
                [
                    'id' => $seriesId,
                    'name' => "Seerah Chronicles #{$s}",
                    'name_bn' => "সীরাত কাহিনী #{$s}",
                    'type' => 'tvshow',
                    'description' => "Multi-season educational series #{$s} (synthetic demo).",
                    'description_bn' => "বহু-সিজন শিক্ষামূলক সিরিজ #{$s}।",
                    'movie_access' => 'paid',
                    'plan_id' => DB::table('plan')->where('level', '>=', 1)->orderBy('level')->value('id'),
                    'release_date' => $releaseDate,
                    'status' => 1,
                    'created_by' => $creator->getKey(),
                    'updated_by' => $creator->getKey(),
                    'created_at' => $now->copy()->subDays(30)->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]
            );
            $ctx->track('entertainments', $seriesId, 'series');
            $seriesList[] = ['id' => $seriesId, 'title' => "Seerah Chronicles #{$s}", 'release_date' => $releaseDate];

            for ($sn = 1; $sn <= $seasonsPerSeries; $sn++) {
                $seasonSlug = "demo-series-{$s}-s{$sn}";
                $seasonId = DB::table('seasons')->where('slug', $seasonSlug)->value('id') ?: $ctx->deterministicUuid("season:{$s}:{$sn}");
                DB::table('seasons')->updateOrInsert(
                    ['slug' => $seasonSlug],
                    [
                        'id' => $seasonId,
                        'entertainment_id' => $seriesId,
                        'name' => "Season {$sn}",
                        'season_number' => $sn,
                        'season_index' => $sn,
                        'access' => 'paid',
                        'status' => 1,
                        'created_by' => $creator->getKey(),
                        'created_at' => $now->copy()->subDays(28)->toDateTimeString(),
                        'updated_at' => $now->toDateTimeString(),
                    ]
                );
                $ctx->track('seasons', $seasonId, 'season');

                for ($ep = 1; $ep <= $cfg['episodes_per_season']; $ep++) {
                    $epSlug = "demo-series-{$s}-s{$sn}-e{$ep}";
                    $epId = DB::table('episodes')->where('slug', $epSlug)->value('id') ?: $ctx->deterministicUuid("episode:{$s}:{$sn}:{$ep}");
                    $assetId = $readyAssetIds !== [] ? $readyAssetIds[($s + $sn + $ep) % count($readyAssetIds)] : null;
                    DB::table('episodes')->updateOrInsert(
                        ['slug' => $epSlug],
                        [
                            'id' => $epId,
                            'entertainment_id' => $seriesId,
                            'season_id' => $seasonId,
                            'name' => "Episode {$ep}: Chapter {$sn}.{$ep}",
                            'name_bn' => "পর্ব {$ep}: অধ্যায় {$sn}.{$ep}",
                            'episode_number' => $ep,
                            'access' => 'paid',
                            'duration' => '00:25:00',
                            'release_date' => $releaseDate,
                            'media_asset_id' => $assetId,
                            'status' => 1,
                            'created_by' => $creator->getKey(),
                            'created_at' => $now->copy()->subDays(25)->toDateTimeString(),
                            'updated_at' => $now->toDateTimeString(),
                        ]
                    );
                    $ctx->track('episodes', $epId, 'episode');
                    $episodeList[] = [
                        'id' => $epId,
                        'series_id' => $seriesId,
                        'season_id' => $seasonId,
                        'episode_number' => $ep,
                        'duration_seconds' => 1500,
                    ];
                }
            }
        }
        $ctx->entities['series'] = $seriesList;
        $ctx->entities['episodes'] = $episodeList;

        // 4. Standalone Educational Videos
        $videos = [];
        for ($v = 1; $v <= $cfg['videos']; $v++) {
            $slug = "demo-video-{$v}";
            $existingVid = DB::table('videos')->where('slug', $slug)->value('id');
            $assetId = $readyAssetIds !== [] ? $readyAssetIds[($v - 1) % count($readyAssetIds)] : null;
            $payload = [
                'name' => "Ethical Reflections #{$v}",
                'name_bn' => "নৈতিক ভাবনা #{$v}",
                'slug' => $slug,
                'access' => $v % 4 === 0 ? 'free' : 'paid',
                'type' => 'video',
                'duration' => '00:12:00',
                'release_date' => $ctx->asOfDhaka->copy()->subDays($v % 30)->toDateString(),
                'media_asset_id' => $assetId,
                'status' => 1,
                'created_by' => $creator->getKey(),
                'created_at' => $now->copy()->subDays(20)->toDateTimeString(),
                'updated_at' => $now->toDateTimeString(),
            ];
            if ($existingVid) {
                DB::table('videos')->where('id', $existingVid)->update($payload);
                $vidId = (int) $existingVid;
            } else {
                $vidId = (int) DB::table('videos')->insertGetId($payload);
                $ctx->track('videos', $vidId, 'video');
            }
            $videos[] = ['id' => $vidId, 'duration_seconds' => 720];
        }
        $ctx->entities['videos'] = $videos;
    }
}
