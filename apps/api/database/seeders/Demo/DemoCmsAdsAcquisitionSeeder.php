<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use Illuminate\Support\Facades\DB;

final class DemoCmsAdsAcquisitionSeeder
{
    public function run(DemoContext $ctx): void
    {
        $now = $ctx->asOfUtc;
        $contentMgr = $ctx->entities['staff']['content_manager'];
        $reviewer = $ctx->entities['staff']['content_reviewer'];
        $commercialLead = $ctx->entities['staff']['commercial_lead'];
        $financeChecker = $ctx->entities['staff']['finance_checker'];
        $marketingLead = $ctx->entities['staff']['marketing_lead'];
        $movies = $ctx->entities['movies'] ?? [];
        $licensors = $ctx->entities['licensors'] ?? [];
        $depts = $ctx->entities['departments'] ?? [];

        // 1. Content Suitability Criteria (/dashboard/content/suitability/)
        $criteria = [
            ['family_values', 'Family & Ethical Values', 'পারিবারিক ও নৈতিক মূল্যবোধ', 'Verify absence of gratuitous violence or inappropriate themes.'],
            ['historical_accuracy', 'Historical Context Accuracy', 'ঐতিহাসিক প্রেক্ষাপটের সঠিকতা', 'Ensure documentary claims align with verified historical sources.'],
            ['age_rating_alignment', 'Age Classification Alignment', 'বয়স-উপযোগী রেটিং যাচাই', 'Confirm PG/U/13+ classification matches visuals and dialogue.'],
            ['language_subtitles', 'Bangla & English Subtitles', 'বাংলা ও ইংরেজি সাবটাইটেল মান', 'Verify subtitle timing and respectful translation quality.'],
            ['audio_clarity', 'Audio & Caption Clarity', 'অডিও ও ক্যাপশন স্পষ্টতা', 'Confirm normalized dialogue levels and clean background audio.'],
        ];
        foreach ($criteria as $idx => [$code, $label, $labelBn, $guidance]) {
            $id = DB::table('content_suitability_criteria')->where('code', $code)->value('id')
                ?: $ctx->deterministicUuid("suitability:{$code}");
            DB::table('content_suitability_criteria')->updateOrInsert(
                ['code' => $code],
                [
                    'id' => $id,
                    'label' => $label,
                    'label_bn' => $labelBn,
                    'guidance' => $guidance,
                    'enabled' => 1,
                    'sort_order' => $idx + 1,
                    'created_by' => $reviewer->getKey(),
                    'updated_by' => $reviewer->getKey(),
                    'created_at' => $now->copy()->subDays(60)->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]
            );
            $ctx->track('content_suitability_criteria', $id, 'suitability');
        }

        // 2. Content Archive Events (/dashboard/content/archive/)
        foreach (array_slice($movies, -3) as $idx => $mov) {
            $archId = $ctx->deterministicUuid("archive:{$mov['id']}");
            $restored = $idx === 2;
            DB::table('admin_content_archive_events')->updateOrInsert(
                ['id' => $archId],
                [
                    'content_type' => 'movie',
                    'content_id' => $mov['id'],
                    'previous_status' => 1,
                    'archive_reason' => 'Scheduled licensing window rotation (demo archive fixture).',
                    'archived_by' => $contentMgr->getKey(),
                    'archived_at' => $now->copy()->subDays(12 - $idx)->toDateTimeString(),
                    'restored_by' => $restored ? $reviewer->getKey() : null,
                    'restore_reason' => $restored ? 'License renewed for Bangladesh territory.' : null,
                    'restored_at' => $restored ? $now->copy()->subDays(2)->toDateTimeString() : null,
                    'created_at' => $now->copy()->subDays(12 - $idx)->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]
            );
            $ctx->track('admin_content_archive_events', $archId, 'archive');
        }

        // 3. CMS Pages & Revisions (/dashboard/cms/pages/)
        $pages = [
            ['about-noor', 'About NOOR Islamic Cinema', 'নূর ইসলামিক সিনেমা সম্পর্কে', 'Curated family-friendly streaming across Bangladesh.'],
            ['terms-of-service', 'Terms of Service', 'ব্যবহারের শর্তাবলী', 'Subscription, PPV rental, and fair-use terms for Bangladesh customers.'],
            ['privacy-policy', 'Privacy Policy', 'গোপনীয়তা নীতি', 'Consent-driven analytics and personal data protection policy.'],
            ['refund-policy', 'Refund & Cancellation Policy', 'রিফান্ড ও বাতিলকরণ নীতি', 'SSLCOMMERZ payment verification and refund eligibility guidelines.'],
        ];
        $pageRevs = [];
        foreach ($pages as $idx => [$slug, $name, $nameBn, $desc]) {
            $pageId = DB::table('pages')->where('slug', $slug)->value('id');
            if (! $pageId) {
                $pageId = (int) DB::table('pages')->insertGetId([
                    'slug' => $slug,
                    'name' => $name,
                    'name_bn' => $nameBn,
                    'sequence' => $idx + 1,
                    'description' => "<p>{$desc}</p>",
                    'description_bn' => "<p>{$nameBn} — বিস্তারিত তথ্য।</p>",
                    'status' => 1,
                    'created_by' => $contentMgr->getKey(),
                    'created_at' => $now->copy()->subDays(40)->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]);
                $ctx->track('pages', $pageId, 'cms_pages');
            }
            $revId = $ctx->deterministicUuid("cms-page-rev:{$slug}");
            $status = $idx === 0 ? 'in_review' : 'approved';
            DB::table('admin_cms_page_revisions')->updateOrInsert(
                ['id' => $revId],
                [
                    'page_id' => $pageId,
                    'operation' => 'update',
                    'slug' => $slug,
                    'name' => $name,
                    'name_bn' => $nameBn,
                    'description' => "<p>{$desc}</p>",
                    'description_bn' => "<p>{$nameBn} — আপডেটকৃত তথ্য।</p>",
                    'status' => $status,
                    'submitted_by' => $contentMgr->getKey(),
                    'submitted_at' => $now->copy()->subDays(2)->toDateTimeString(),
                    'reviewed_by' => $status === 'approved' ? $reviewer->getKey() : null,
                    'reviewed_at' => $status === 'approved' ? $now->copy()->subDay()->toDateTimeString() : null,
                    'change_reason' => 'Annual bilingual policy refresh.',
                    'created_at' => $now->copy()->subDays(2)->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]
            );
            $ctx->track('admin_cms_page_revisions', $revId, 'cms_pages');
            if ($status === 'in_review') {
                $pageRevs[] = $revId;
            }
        }
        $ctx->entities['in_review_page_revisions'] = $pageRevs;

        // 4. CMS FAQs & Revisions (/dashboard/cms/faqs/)
        $faqs = [
            ['How do I pay for a subscription in Bangladesh?', 'বাংলাদেশে সাবস্ক্রিপশনের পেমেন্ট কীভাবে করবো?', 'You can pay securely in BDT using SSLCOMMERZ (bKash, Nagad, cards, or internet banking) on our website.'],
            ['Can I watch on Android TV and mobile?', 'আমি কি অ্যান্ড্রয়েড টিভি ও মোবাইলে দেখতে পারবো?', 'Yes, mobile and TV apps are consumption-ready once your account has an active entitlement.'],
            ['How long is a PPV movie rental valid?', 'পিপিভি মুভি রেন্টাল কতদিন বৈধ থাকে?', 'Rentals remain valid for 48 hours after first playback starts, within the offer window.'],
            ['How do I request my personal data export?', 'আমার ব্যক্তিগত ডেটা এক্সপোর্ট কীভাবে অনুরোধ করবো?', 'Submit a privacy request from your account settings or contact Customer Support.'],
        ];
        foreach ($faqs as $idx => [$q, $qBn, $a]) {
            $faqId = DB::table('faqs')->where('question', $q)->value('id');
            if (! $faqId) {
                $faqId = (int) DB::table('faqs')->insertGetId([
                    'public_id' => $ctx->deterministicUuid("faq-pub:{$idx}"),
                    'question' => $q,
                    'question_bn' => $qBn,
                    'answer' => $a,
                    'answer_bn' => "{$qBn} — বিস্তারিত উত্তর।",
                    'status' => 1,
                    'created_by' => $contentMgr->getKey(),
                    'created_at' => $now->copy()->subDays(30)->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]);
                $ctx->track('faqs', $faqId, 'cms_faqs');
            }
            $revId = $ctx->deterministicUuid("cms-faq-rev:{$idx}");
            DB::table('admin_cms_faq_revisions')->updateOrInsert(
                ['id' => $revId],
                [
                    'faq_id' => $faqId,
                    'operation' => 'create',
                    'question' => $q,
                    'question_bn' => $qBn,
                    'answer' => $a,
                    'answer_bn' => "{$qBn} — বিস্তারিত উত্তর।",
                    'publish_status' => 1,
                    'source_hash' => hash('sha256', $q),
                    'status' => $idx === 0 ? 'in_review' : 'approved',
                    'submitted_by' => $contentMgr->getKey(),
                    'submitted_at' => $now->copy()->subDays(2)->toDateTimeString(),
                    'reviewed_by' => $idx === 0 ? null : $reviewer->getKey(),
                    'reviewed_at' => $idx === 0 ? null : $now->copy()->subDay()->toDateTimeString(),
                    'created_at' => $now->copy()->subDays(2)->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]
            );
        }

        // 5. CMS Blogs & Revisions (/dashboard/cms/blogs/)
        $blogs = [
            ['Golden Age of Islamic Scholarship', 'ইসলামী জ্ঞানচর্চার স্বর্ণযুগ', 'golden-age-islamic-scholarship', 'History'],
            ['Curating Family-Safe Streaming for Bangladesh', 'বাংলাদেশের পরিবারের জন্য নিরাপদ স্ট্রিমিং', 'family-safe-streaming-bangladesh', 'Editorial'],
            ['Behind the Scenes: Seerah Chronicles', 'নেপথ্যের গল্প: সীরাত কাহিনী', 'behind-scenes-seerah-chronicles', 'Production'],
        ];
        foreach ($blogs as $idx => [$title, $titleBn, $slug, $cat]) {
            $blogId = DB::table('blogs')->where('slug', $slug)->value('id');
            if (! $blogId) {
                $blogId = (int) DB::table('blogs')->insertGetId([
                    'title' => $title,
                    'title_bn' => $titleBn,
                    'slug' => $slug,
                    'summary' => "Editorial article: {$title}.",
                    'summary_bn' => "সম্পাদকীয় নিবন্ধ: {$titleBn}।",
                    'content' => "<p>{$title} — full article fixture for NOOR Islamic Cinema.</p>",
                    'content_bn' => "<p>{$titleBn} — পূর্ণাঙ্গ নিবন্ধ।</p>",
                    'category' => $cat,
                    'category_bn' => $cat,
                    'tags' => json_encode(['noor', 'editorial']),
                    'tags_bn' => json_encode(['নূর']),
                    'author_name' => 'NOOR Editorial Desk',
                    'reading_time' => 4,
                    'status' => 1,
                    'created_at' => $now->copy()->subDays(15)->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]);
                $ctx->track('blogs', $blogId, 'cms_blogs');
            }
            $revId = $ctx->deterministicUuid("cms-blog-rev:{$slug}");
            DB::table('admin_cms_blog_revisions')->updateOrInsert(
                ['id' => $revId],
                [
                    'blog_id' => $blogId,
                    'operation' => 'update',
                    'title' => $title,
                    'title_bn' => $titleBn,
                    'slug' => $slug,
                    'summary' => "Editorial article: {$title}.",
                    'summary_bn' => "সম্পাদকীয় নিবন্ধ: {$titleBn}।",
                    'content' => "<p>{$title} — full article fixture.</p>",
                    'content_bn' => "<p>{$titleBn} — পূর্ণাঙ্গ নিবন্ধ।</p>",
                    'category' => $cat,
                    'publish_status' => 1,
                    'source_hash' => hash('sha256', $slug),
                    'status' => $idx === 0 ? 'in_review' : 'approved',
                    'submitted_by' => $contentMgr->getKey(),
                    'submitted_at' => $now->copy()->subDays(2)->toDateTimeString(),
                    'reviewed_by' => $idx === 0 ? null : $reviewer->getKey(),
                    'reviewed_at' => $idx === 0 ? null : $now->copy()->subDay()->toDateTimeString(),
                    'created_at' => $now->copy()->subDays(2)->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]
            );
        }

        // 6. VAST & Custom Ads (/dashboard/advertising/)
        $vastId = DB::table('vast_ads_setting')->where('name', 'NOOR Pre-Roll Crescent Sponsor')->value('id');
        if (! $vastId) {
            $vastId = (int) DB::table('vast_ads_setting')->insertGetId([
                'public_id' => $ctx->deterministicUuid('vast:crescent-preroll'),
                'name' => 'NOOR Pre-Roll Crescent Sponsor',
                'type' => 'preroll',
                'url' => 'https://demo-ads.invalid/vast/crescent-preroll.xml',
                'duration' => '15',
                'target_type' => 'movie',
                'target_selection' => json_encode([]),
                'enable_skip' => 1,
                'skip_after' => '5',
                'frequency' => 2,
                'start_date' => $ctx->asOfDhaka->copy()->subDays(15)->toDateString(),
                'end_date' => $ctx->asOfDhaka->copy()->addDays(45)->toDateString(),
                'is_enable' => 1,
                'status' => 1,
                'created_at' => $now->copy()->subDays(15)->toDateTimeString(),
                'updated_at' => $now->toDateTimeString(),
            ]);
            $ctx->track('vast_ads_setting', $vastId, 'vast_ads');
        }
        $vastRevId = $ctx->deterministicUuid('vast-rev:1');
        DB::table('admin_vast_campaign_revisions')->updateOrInsert(
            ['id' => $vastRevId],
            [
                'campaign_id' => $vastId,
                'operation' => 'update',
                'snapshot' => json_encode(['name' => 'NOOR Pre-Roll Crescent Sponsor', 'frequency' => 2]),
                'source_hash' => hash('sha256', "vast:{$vastId}"),
                'status' => 'in_review',
                'submitted_by' => $marketingLead->getKey(),
                'submitted_at' => $now->copy()->subDay()->toDateTimeString(),
                'change_reason' => 'Adjust evening frequency cap.',
                'created_at' => $now->copy()->subDay()->toDateTimeString(),
                'updated_at' => $now->toDateTimeString(),
            ]
        );

        $customAdId = DB::table('custom_ads_setting')->where('name', 'Ramadan Book Fair Banner')->value('id');
        if (! $customAdId) {
            $customAdId = (int) DB::table('custom_ads_setting')->insertGetId([
                'name' => 'Ramadan Book Fair Banner',
                'type' => 'banner',
                'url_type' => 'external',
                'placement' => 'home_banner',
                'redirect_url' => 'https://demo-ads.invalid/book-fair',
                'duration' => '10',
                'skip_enabled' => 0,
                'max_views' => 10000,
                'is_enable' => 1,
                'status' => 1,
                'start_date' => $ctx->asOfDhaka->copy()->subDays(10)->toDateString(),
                'end_date' => $ctx->asOfDhaka->copy()->addDays(30)->toDateString(),
                'created_at' => $now->copy()->subDays(10)->toDateTimeString(),
                'updated_at' => $now->toDateTimeString(),
            ]);
            $ctx->track('custom_ads_setting', $customAdId, 'custom_ads');
        }

        // 7. Content Acquisition Pipeline (/dashboard/content/acquisition/)
        $acqTitles = [
            ['Echoes of Baghdad', 'বাগদাদের প্রতিধ্বনি', 'approved', 'movie'],
            ['Stories of the Righteous', 'সৎকর্মশীলদের গল্প', 'pending_approval', 'tvshow'],
            ['Architectural Wonders of Dhaka', 'ঢাকার স্থাপত্য বিস্ময়', 'negotiating', 'movie'],
            ['Young Explorers Series', 'তরুণ অভিযাত্রী সিরিজ', 'proposal', 'tvshow'],
        ];
        foreach ($acqTitles as $idx => [$title, $titleBn, $stage, $cType]) {
            if ($licensors === []) {
                break;
            }
            $oppId = $ctx->deterministicUuid("acq-opp:{$idx}");
            $licId = $licensors[$idx % count($licensors)];
            DB::table('content_acquisition_opportunities')->updateOrInsert(
                ['id' => $oppId],
                [
                    'licensor_id' => $licId,
                    'content_type' => $cType,
                    'content_title' => $title,
                    'content_title_bn' => $titleBn,
                    'synopsis' => "Acquisition proposal for {$title}.",
                    'proposal_rationale' => 'Strong family & educational demand in Bangladesh.',
                    'original_language' => $idx % 2 === 0 ? 'bn' : 'en',
                    'territory_codes' => json_encode(['BD']),
                    'proposed_rights_start_date' => $ctx->asOfDhaka->toDateString(),
                    'proposed_rights_end_date' => $ctx->asOfDhaka->copy()->addYear()->toDateString(),
                    'stage' => $stage,
                    'created_by' => $commercialLead->getKey(),
                    'submitted_by' => $stage !== 'proposal' ? $commercialLead->getKey() : null,
                    'reviewed_by' => $stage === 'approved' ? $financeChecker->getKey() : null,
                    'submitted_at' => $stage !== 'proposal' ? $now->copy()->subDays(5)->toDateTimeString() : null,
                    'reviewed_at' => $stage === 'approved' ? $now->copy()->subDays(2)->toDateTimeString() : null,
                    'created_at' => $now->copy()->subDays(12)->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]
            );
            $ctx->track('content_acquisition_opportunities', $oppId, 'acquisition');

            $logId = $ctx->deterministicUuid("acq-log:{$idx}");
            DB::table('content_acquisition_negotiation_logs')->updateOrInsert(
                ['id' => $logId],
                [
                    'opportunity_id' => $oppId,
                    'contact_method' => 'email',
                    'summary' => "Discussed Bangladesh territory exclusivity & MG terms for {$title}.",
                    'follow_up' => 'Send revised Bengali dubbing addendum.',
                    'recorded_by' => $commercialLead->getKey(),
                    'created_at' => $now->copy()->subDays(4)->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]
            );

            if ($idx < 2) {
                $verId = $ctx->deterministicUuid("acq-contract-ver:{$idx}");
                $commId = $ctx->deterministicUuid("acq-comm:{$oppId}");
                DB::table('content_acquisition_contract_versions')->updateOrInsert(
                    ['id' => $verId],
                    [
                        'commercial_id' => $commId,
                        'opportunity_id' => $oppId,
                        'contract_version' => 1,
                        'licensor_document_ref' => "DOC-ACQ-{$idx}.pdf",
                        'budget_minor' => 45000000, // 450,000 BDT
                        'approved_cost_minor' => $stage === 'approved' ? 42000000 : 0,
                        'currency' => 'BDT',
                        'obligations' => json_encode(['territory' => 'BD', 'subtitles' => ['bn', 'en']]),
                        'approval_status' => $stage === 'approved' ? 'approved' : 'pending_approval',
                        'submitted_by' => $commercialLead->getKey(),
                        'approved_by' => $stage === 'approved' ? $financeChecker->getKey() : null,
                        'approved_at' => $stage === 'approved' ? $now->copy()->subDays(2)->toDateTimeString() : null,
                        'created_at' => $now->copy()->subDays(3)->toDateTimeString(),
                    ]
                );
                $ctx->track('content_acquisition_contract_versions', $verId, 'acquisition');
            }
        }
    }
}
