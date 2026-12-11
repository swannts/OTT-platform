<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class DemoWebEngagementAndMappingsSeeder
{
    public function run(DemoContext $ctx): void
    {
        $now = $ctx->asOfUtc->toDateTimeString();
        $admin = $ctx->entities['admin'];
        $adminId = $admin->getKey();

        $movies = array_values(array_filter($ctx->entities['movies'] ?? [], fn (array $m): bool => (bool) ($m['is_published'] ?? false)));
        $series = array_values($ctx->entities['series'] ?? []);
        $episodes = array_values($ctx->entities['episodes'] ?? []);
        $genres = array_values($ctx->entities['genres'] ?? []);
        $castCrew = array_values($ctx->entities['cast_crew'] ?? []);
        $customers = array_values(array_filter($ctx->entities['customers'] ?? [], fn (array $c): bool => ($c['segment'] ?? '') !== 'banned'));
        $profiles = $ctx->entities['profiles'] ?? [];

        $mediaAssetIds = array_slice($ctx->entities['media_assets'] ?? $ctx->ownedIds('media_assets'), 0, 10);

        // 0. Seed default storefront banner & content module toggles only when absent (preserve platform config)
        if (Schema::hasTable('mobile_settings')) {
            DB::table('mobile_settings')->insertOrIgnore([
                'slug' => 'banner',
                'name' => 'Banner',
                'position' => 1,
                'value' => '1',
                'type' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
        if (Schema::hasTable('settings')) {
            foreach (['movie', 'tvshow', 'video', 'livetv'] as $modKey) {
                DB::table('settings')->insertOrIgnore([
                    'name' => $modKey,
                    'val' => '1',
                    'type' => 'misc',
                    'datatype' => 'string',
                    'created_by' => $adminId,
                    'updated_by' => $adminId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        // 1. banners (UUID PK)
        if (Schema::hasTable('banners') && $movies !== []) {
            $bannerTargets = array_slice($movies, 0, 4);
            foreach ($bannerTargets as $idx => $mov) {
                $id = $ctx->deterministicUuid("banner:home:{$idx}");
                $row = DB::table('entertainments')->where('id', $mov['id'])->first();
                DB::table('banners')->updateOrInsert(['id' => $id], [
                    'title' => $mov['title'] ?? ($row->name ?? 'Featured Title'),
                    'file_url' => $row->poster_url ?? '/img/demo/banner-default.jpg',
                    'poster_url' => $row->poster_url ?? '/img/demo/poster-default.jpg',
                    'poster_tv_url' => $row->poster_tv_url ?? ($row->poster_url ?? '/img/demo/poster-default.jpg'),
                    'type' => 'movie',
                    'type_id' => $mov['id'],
                    'type_name' => $row->name ?? ($mov['title'] ?? 'Featured Title'),
                    'type_name_bn' => $row->name_bn ?? null,
                    'description' => $row->description ?? 'Featured demo showcase.',
                    'description_bn' => $row->description_bn ?? null,
                    'banner_for' => 'home',
                    'click_url' => null,
                    'starts_at' => $ctx->asOfUtc->copy()->subDays(10)->toDateTimeString(),
                    'ends_at' => $ctx->asOfUtc->copy()->addDays(60)->toDateTimeString(),
                    'status' => 1,
                    'created_by' => $adminId,
                    'updated_by' => $adminId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $ctx->track('banners', $id);
            }
        }

        // 2. clips (UUID PK)
        if (Schema::hasTable('clips') && $movies !== []) {
            foreach (array_slice($movies, 0, 6) as $idx => $mov) {
                $id = $ctx->deterministicUuid("clip:movie:{$idx}");
                $row = DB::table('entertainments')->where('id', $mov['id'])->first();
                DB::table('clips')->updateOrInsert(['id' => $id], [
                    'content_id' => $mov['id'],
                    'content_type' => 'movie',
                    'type' => 'URL',
                    'url' => '/storage/demo/clip-sample-1.mp4',
                    'poster_url' => $row->poster_url ?? null,
                    'tv_poster_url' => $row->poster_tv_url ?? null,
                    'title' => ($mov['title'] ?? ($row->name ?? 'Movie')) . ' — Official Clip #' . ($idx + 1),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $ctx->track('clips', $id);
            }
        }

        // 3. entertainment_gener_mapping (UUID PK)
        if (Schema::hasTable('entertainment_gener_mapping') && $genres !== []) {
            $allEnts = array_merge($movies, $series);
            foreach ($allEnts as $idx => $ent) {
                for ($gOffset = 0; $gOffset < min(2, count($genres)); $gOffset++) {
                    $genreId = $genres[($idx + $gOffset) % count($genres)];
                    $id = $ctx->deterministicUuid("ent-genre:{$ent['id']}:{$genreId}");
                    DB::table('entertainment_gener_mapping')->updateOrInsert(['id' => $id], [
                        'entertainment_id' => $ent['id'],
                        'genre_id' => $genreId,
                        'created_by' => $adminId,
                        'updated_by' => $adminId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $ctx->track('entertainment_gener_mapping', $id);
                }
            }
        }

        // 4. entertainment_talent_mapping (UUID PK)
        if (Schema::hasTable('entertainment_talent_mapping') && $castCrew !== []) {
            $allEnts = array_merge($movies, $series);
            foreach ($allEnts as $idx => $ent) {
                for ($tOffset = 0; $tOffset < min(2, count($castCrew)); $tOffset++) {
                    $talentId = $castCrew[($idx + $tOffset) % count($castCrew)];
                    $id = $ctx->deterministicUuid("ent-talent:{$ent['id']}:{$talentId}");
                    DB::table('entertainment_talent_mapping')->updateOrInsert(['id' => $id], [
                        'entertainment_id' => $ent['id'],
                        'talent_id' => $talentId,
                        'created_by' => $adminId,
                        'updated_by' => $adminId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $ctx->track('entertainment_talent_mapping', $id);
                }
            }
        }

        // 5. subtitles (int AI PK)
        if (Schema::hasTable('subtitles') && $movies !== []) {
            foreach (array_slice($movies, 0, 5) as $mov) {
                foreach ([['Bangla', 'bn', 1], ['English', 'en', 0]] as [$lang, $code, $def]) {
                    $exists = DB::table('subtitles')
                        ->where('entertainment_id', $mov['id'])
                        ->where('language_code', $code)
                        ->value('id');
                    $sid = $exists ?: DB::table('subtitles')->insertGetId([
                        'entertainment_id' => $mov['id'],
                        'type' => 'movie',
                        'language' => $lang,
                        'language_code' => $code,
                        'subtitle_file' => "/subtitles/demo/{$mov['id']}-{$code}.vtt",
                        'is_default' => $def,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $ctx->track('subtitles', (string) $sid);
                }
            }
        }

        // 6. media_asset_tracks (int AI PK)
        if (Schema::hasTable('media_asset_tracks') && $mediaAssetIds !== []) {
            foreach (array_slice($mediaAssetIds, 0, 8) as $mId) {
                foreach ([
                    ['audio', 'bn', 'Bangla Original', 'main', 'audio/mp4', 'bangla-main.m4a', 1, 0],
                    ['subtitle', 'en', 'English Subtitles', 'caption', 'text/vtt', 'english.vtt', 0, 1],
                ] as $ord => [$kind, $lang, $disp, $role, $mime, $fname, $isDef, $isAcc]) {
                    $path = "private/demo/tracks/{$mId}/{$fname}";
                    $exists = DB::table('media_asset_tracks')
                        ->where('media_asset_id', $mId)
                        ->where('path', $path)
                        ->value('id');
                    $tid = $exists ?: DB::table('media_asset_tracks')->insertGetId([
                        'media_asset_id' => $mId,
                        'uploaded_by' => $adminId,
                        'kind' => $kind,
                        'language' => $lang,
                        'original_name' => $fname,
                        'disk' => 'local',
                        'path' => $path,
                        'mime_type' => $mime,
                        'size_bytes' => 245760 + ($ord * 1024),
                        'display_name' => $disp,
                        'role' => $role,
                        'is_default' => $isDef,
                        'is_accessibility' => $isAcc,
                        'is_original' => $kind === 'audio' ? 1 : 0,
                        'sort_order' => $ord + 1,
                        'processing_status' => 'ready',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $ctx->track('media_asset_tracks', (string) $tid);
                }
            }
        }

        // 7. Customer engagement & history tables (watchlists, likes, continue_watch, user_watch_histories, user_search_histories, user_reminder, entertainment_views, devices, visitor_analytics_events, notifications)
        $queries = ['Seerah', 'Cordoba', 'Ibn Battuta', 'Quran', 'Ramadan', 'Live Makkah'];
        foreach (array_slice($customers, 0, 12) as $cIdx => $cust) {
            $uid = $cust['user']->getKey();
            $pid = $profiles[$uid] ?? null;
            $mov = $movies[$cIdx % max(1, count($movies))] ?? null;
            if (! $mov) {
                continue;
            }
            $ep = $episodes[$cIdx % max(1, count($episodes))] ?? null;

            if (Schema::hasTable('watchlists')) {
                $wid = DB::table('watchlists')->where('user_id', $uid)->where('entertainment_id', $mov['id'])->value('id')
                    ?: DB::table('watchlists')->insertGetId([
                        'entertainment_id' => $mov['id'],
                        'user_id' => $uid,
                        'profile_id' => $pid,
                        'type' => 'movie',
                        'created_by' => $uid,
                        'updated_by' => $uid,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                $ctx->track('watchlists', (string) $wid);
            }

            if (Schema::hasTable('likes')) {
                $lid = DB::table('likes')->where('user_id', $uid)->where('entertainment_id', $mov['id'])->value('id')
                    ?: DB::table('likes')->insertGetId([
                        'entertainment_id' => $mov['id'],
                        'user_id' => $uid,
                        'profile_id' => $pid,
                        'is_like' => 1,
                        'type' => 'movie',
                        'created_by' => $uid,
                        'updated_by' => $uid,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                $ctx->track('likes', (string) $lid);
            }

            if (Schema::hasTable('continue_watch')) {
                $cwid = DB::table('continue_watch')->where('user_id', $uid)->where('entertainment_id', $mov['id'])->value('id')
                    ?: DB::table('continue_watch')->insertGetId([
                        'entertainment_id' => $mov['id'],
                        'user_id' => $uid,
                        'profile_id' => $pid,
                        'entertainment_type' => 'movie',
                        'watched_time' => '00:18:30',
                        'total_watched_time' => '01:12:00',
                        'episode_id' => $ep['id'] ?? null,
                        'created_by' => $uid,
                        'updated_by' => $uid,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                $ctx->track('continue_watch', (string) $cwid);
            }

            if (Schema::hasTable('user_watch_histories')) {
                $whId = DB::table('user_watch_histories')->where('user_id', $uid)->where('entertainment_id', $mov['id'])->value('id')
                    ?: DB::table('user_watch_histories')->insertGetId([
                        'entertainment_id' => $mov['id'],
                        'user_id' => $uid,
                        'profile_id' => $pid,
                        'entertainment_type' => 'movie',
                        'created_by' => $uid,
                        'updated_by' => $uid,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                $ctx->track('user_watch_histories', (string) $whId);
            }

            if (Schema::hasTable('user_search_histories')) {
                $qText = $queries[$cIdx % count($queries)];
                $shId = DB::table('user_search_histories')->where('user_id', $uid)->where('search_query', $qText)->value('id')
                    ?: DB::table('user_search_histories')->insertGetId([
                        'user_id' => $uid,
                        'profile_id' => $pid,
                        'search_query' => $qText,
                        'search_id' => $mov['id'],
                        'type' => 'movie',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                $ctx->track('user_search_histories', (string) $shId);
            }

            if (Schema::hasTable('user_reminder') && $cIdx < 6) {
                $remId = DB::table('user_reminder')->where('user_id', $uid)->where('entertainment_id', $mov['id'])->value('id')
                    ?: DB::table('user_reminder')->insertGetId([
                        'entertainment_id' => $mov['id'],
                        'user_id' => $uid,
                        'profile_id' => $pid,
                        'release_date' => $ctx->asOfUtc->copy()->addDays(7)->toDateString(),
                        'is_remind' => 1,
                        'created_by' => $uid,
                        'updated_by' => $uid,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                $ctx->track('user_reminder', (string) $remId);
            }

            if (Schema::hasTable('entertainment_views')) {
                $evId = DB::table('entertainment_views')->where('user_id', $uid)->where('entertainment_id', $mov['id'])->value('id')
                    ?: DB::table('entertainment_views')->insertGetId([
                        'entertainment_id' => $mov['id'],
                        'user_id' => $uid,
                        'profile_id' => $pid,
                        'created_by' => $uid,
                        'updated_by' => $uid,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                $ctx->track('entertainment_views', (string) $evId);
            }

            if (Schema::hasTable('devices') && empty($ctx->entities['devices'][$uid])) {
                $devKey = "demo-device-{$uid}";
                $did = DB::table('devices')->where('user_id', $uid)->where('device_id', $devKey)->value('id')
                    ?: DB::table('devices')->insertGetId([
                        'user_id' => $uid,
                        'device_id' => $devKey,
                        'device_name' => $cIdx % 2 === 0 ? 'Dhaka Web Browser' : 'Android Mobile',
                        'active_profile' => $pid,
                        'platform' => $cIdx % 2 === 0 ? 'web' : 'android',
                        'last_activity' => $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                $ctx->track('devices', (string) $did);
            }

            if (Schema::hasTable('visitor_analytics_events')) {
                $vevUuid = $ctx->deterministicUuid("visitor-ev:{$cIdx}");
                $existingVev = DB::table('visitor_analytics_events')->where('event_id', $vevUuid)->value('id');
                $vid = $existingVev ?: DB::table('visitor_analytics_events')->insertGetId([
                    'event_id' => $vevUuid,
                    'visitor_id' => $ctx->deterministicUuid("visitor:{$uid}"),
                    'event_name' => 'page_view',
                    'path' => '/movies/' . $mov['id'],
                    'content_type' => 'movie',
                    'content_id' => $mov['id'],
                    'progress_percent' => 50,
                    'occurred_at' => $ctx->asOfUtc->copy()->subHours($cIdx + 1)->toDateTimeString(),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $ctx->track('visitor_analytics_events', (string) $vid);
            }

            if (Schema::hasTable('notifications') && $cIdx < 6) {
                $nid = $ctx->deterministicUuid("notification:user:{$uid}");
                DB::table('notifications')->updateOrInsert(['id' => $nid], [
                    'type' => 'App\\Notifications\\SubscriptionActivatedNotification',
                    'notifiable_type' => 'App\\Models\\User',
                    'notifiable_id' => $uid,
                    'data' => json_encode([
                        'title' => 'Welcome to NOOR Demo',
                        'body' => 'Your synthetic Bangladesh demo account is ready.',
                        'dataset_id' => $ctx->datasetId,
                    ], JSON_THROW_ON_ERROR),
                    'read_at' => $cIdx % 2 === 0 ? $now : null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $ctx->track('notifications', $nid);
            }
        }
    }
}
