<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use App\Services\Analytics\AnalyticsMetricRegistryService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class DemoReferenceDataSeeder
{
    public function run(DemoContext $ctx): void
    {
        app(AnalyticsMetricRegistryService::class)->syncCanonicalDefinitions();
        $now = $ctx->asOfUtc->toDateTimeString();

        // 1. Chart of Accounts (GL Accounts)
        $accounts = [
            ['1000', 'SSLCOMMERZ Clearing & Cash (BDT)', 'asset'],
            ['1100', 'Accounts Receivable (BDT)', 'asset'],
            ['2000', 'Accounts Payable (BDT)', 'liability'],
            ['2100', 'Royalty Liabilities (BDT)', 'liability'],
            ['4000', 'Subscription Revenue (BDT)', 'revenue'],
            ['4100', 'PPV & Rental Revenue (BDT)', 'revenue'],
            ['4200', 'Advertising Revenue (BDT)', 'revenue'],
            ['5000', 'Content Licensing & Royalty Expense (BDT)', 'expense'],
            ['5100', 'Gateway Processing Fees (BDT)', 'expense'],
            ['5200', 'Marketing & Acquisition Expense (BDT)', 'expense'],
        ];
        foreach ($accounts as [$code, $name, $type]) {
            if (! DB::table('finance_gl_accounts')->where('code', $code)->exists()) {
                DB::table('finance_gl_accounts')->insert([
                    'id' => $ctx->deterministicUuid("gl:{$code}"),
                    'code' => $code,
                    'name' => $name,
                    'account_type' => $type,
                    'is_active' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        // 2. Illustrative Demo Tax Rule (explicitly synthetic; preserve existing non-demo or prior seeded timestamps)
        if (! DB::table('finance_tax_rules')->where('code', 'DEMO-BD-VAT-15')->exists()) {
            DB::table('finance_tax_rules')->insert([
                'id' => $ctx->deterministicUuid('tax:demo-vat'),
                'code' => 'DEMO-BD-VAT-15',
                'name' => 'Illustrative Demo VAT 15% (Non-Legal Fixture)',
                'scope' => 'subscription',
                'rate_bps' => 1500,
                'is_inclusive' => 1,
                'is_active' => 1,
                'effective_from' => $ctx->asOfDhaka->copy()->subDays(365)->toDateString(),
                'effective_to' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // 3. Media Transcode Profile
        if (Schema::hasTable('media_transcode_profiles') && ! DB::table('media_transcode_profiles')->where('name', 'NOOR Standard ABR')->exists()) {
            DB::table('media_transcode_profiles')->insert([
                'id' => $ctx->deterministicUuid('transcode:standard'),
                'name' => 'NOOR Standard ABR',
                'heights' => json_encode([480, 720, 1080]),
                'video_codec' => 'h264',
                'audio_bitrate_kbps' => 128,
                'is_default' => 1,
                'is_active' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // 4. Plan Limitations
        $limitations = [
            ['slug' => 'ads', 'title' => 'Advertisements', 'description' => 'Whether advertisements are shown.'],
            ['slug' => 'device-limit', 'title' => 'Simultaneous streams', 'description' => 'Maximum concurrent playback sessions.'],
            ['slug' => 'profile-limit', 'title' => 'Profiles', 'description' => 'Maximum household profiles.'],
            ['slug' => 'max-video-quality', 'title' => 'Maximum video quality', 'description' => 'Highest permitted playback quality.'],
        ];
        foreach ($limitations as $limitation) {
            if (! DB::table('planlimitation')->where('slug', $limitation['slug'])->exists()) {
                DB::table('planlimitation')->insert($limitation + ['status' => 1, 'created_at' => $now, 'updated_at' => $now]);
            }
        }

        // 5. Bilingual Islamic-oriented Genres
        $genres = [
            ['islamic-history', 'Islamic History', 'ইসলামের ইতিহাস'],
            ['seerah-civilization', 'Seerah & Civilization', 'সীরাত ও সভ্যতা'],
            ['family-drama', 'Family Drama', 'পারিবারিক নাটক'],
            ['kids-animation', 'Children Animation', 'শিশুতোষ অ্যানিমেশন'],
            ['quran-learning', 'Quran Learning', 'কুরআন শিক্ষা'],
            ['documentary', 'Educational Documentary', 'শিক্ষামূলক প্রামাণ্যচিত্র'],
            ['ethics-society', 'Ethics & Society', 'নৈতিকতা ও সমাজ'],
            ['short-films', 'Short Films', 'স্বল্পদৈর্ঘ্য চলচ্চিত্র'],
        ];
        $genreIds = [];
        foreach ($genres as [$slug, $en, $bn]) {
            $existingId = DB::table('genres')->where('slug', $slug)->value('id');
            $id = $existingId ?? $ctx->deterministicUuid("genre:{$slug}");
            if ($existingId === null) {
                DB::table('genres')->insert([
                    'id' => $id,
                    'slug' => $slug,
                    'name' => $en,
                    'name_bn' => $bn,
                    'description' => "{$en} curated for NOOR Islamic Cinema.",
                    'description_bn' => "{$bn} — নূর ইসলামিক সিনেমা।",
                    'status' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
            $genreIds[$slug] = $id;
            $ctx->track('genres', $id, 'reference');
        }
        $ctx->entities['genres'] = $genreIds;

        // 6. Fictional Cast & Crew
        $crew = [
            ['Tariqul Islam', 'director', 'Director'],
            ['Farhana Yasmin', 'director', 'Documentary Filmmaker'],
            ['Mahmudul Hasan', 'actor', 'Lead Actor'],
            ['Nusrat Jahan', 'actor', 'Voice & Drama Artist'],
            ['Sajidul Karim', 'actor', 'Narrator'],
            ['Rafiqul Alam', 'director', 'Animation Director'],
        ];
        $castIds = [];
        foreach ($crew as $idx => [$name, $type, $desig]) {
            $id = $ctx->deterministicUuid("cast:{$idx}:{$name}");
            if (! DB::table('cast_crew')->where('id', $id)->exists()) {
                DB::table('cast_crew')->insert([
                    'id' => $id,
                    'name' => $name,
                    'type' => $type,
                    'designation' => $desig,
                    'bio' => "Fictional {$desig} created for synthetic catalog demonstration.",
                    'place_of_birth' => 'Dhaka, Bangladesh',
                    'status' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
            $castIds[] = $id;
            $ctx->track('cast_crew', $id, 'reference');
        }
        $ctx->entities['cast_crew'] = $castIds;
    }
}
