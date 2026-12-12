<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class DemoLiveTvAdMarketingSupportSeeder
{
    public function run(DemoContext $ctx): void
    {
        $cfg = $ctx->profileConfig();
        $now = $ctx->asOfUtc;
        $contentMgr = $ctx->entities['staff']['content_manager'];
        $marketingLead = $ctx->entities['staff']['marketing_lead'];
        $financeChecker = $ctx->entities['staff']['finance_checker'];
        $supportAgent = $ctx->entities['staff']['support_agent'];
        $customers = array_values($ctx->entities['customers'] ?? []);

        // 1. Live TV Categories, Channels, Streams & EPG Schedules
        $catId = DB::table('live_tv_category')->where('slug', 'demo-islamic-channels')->value('id')
            ?: $ctx->deterministicUuid('livetv-cat:islamic');
        DB::table('live_tv_category')->updateOrInsert(
            ['slug' => 'demo-islamic-channels'],
            [
                'id' => $catId,
                'name' => 'Islamic & Educational Channels',
                'description' => 'Curated Live TV channels for NOOR Islamic Cinema.',
                'status' => 1,
                'created_by' => $contentMgr->getKey(),
                'created_at' => $now->copy()->subDays(30)->toDateTimeString(),
                'updated_at' => $now->toDateTimeString(),
            ]
        );
        $ctx->track('live_tv_category', $catId, 'livetv');

        $channels = [];
        for ($c = 1; $c <= $cfg['channels']; $c++) {
            $slug = "demo-livetv-{$c}";
            $chId = DB::table('live_tv_channel')->where('slug', $slug)->value('id') ?: $ctx->deterministicUuid("livetv-ch:{$c}");
            $isActive = $c !== $cfg['channels'] || $cfg['channels'] === 1;
            DB::table('live_tv_channel')->updateOrInsert(
                ['slug' => $slug],
                [
                    'id' => $chId,
                    'name' => "NOOR Live Channel #{$c}",
                    'name_bn' => "নূর লাইভ চ্যানেল #{$c}",
                    'category_id' => $catId,
                    'access' => $c === 1 ? 'free' : 'paid',
                    'description' => "Live educational broadcast #{$c} (synthetic fixture).",
                    'description_bn' => "লাইভ শিক্ষামূলক সম্প্রচার #{$c}।",
                    'status' => $isActive ? 1 : 0,
                    'created_by' => $contentMgr->getKey(),
                    'created_at' => $now->copy()->subDays(30)->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]
            );
            $ctx->track('live_tv_channel', $chId, 'livetv');

            $mapId = DB::table('live_tv_stream_content_mapping')->where('tv_channel_id', $chId)->value('id')
                ?: $ctx->deterministicUuid("livetv-stream:{$c}");
            DB::table('live_tv_stream_content_mapping')->updateOrInsert(
                ['tv_channel_id' => $chId],
                [
                    'id' => $mapId,
                    'type' => 't_url',
                    'stream_type' => 'HLS',
                    'server_url' => "https://demo-stream.invalid/live/{$slug}/master.m3u8",
                    'server_url1' => "https://demo-stream.invalid/live/{$slug}/backup.m3u8",
                    'created_by' => $contentMgr->getKey(),
                    'created_at' => $now->copy()->subDays(30)->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]
            );

            // EPG Schedule
            DB::table('live_tv_program_schedules')->updateOrInsert(
                ['channel_id' => $chId, 'title' => "Morning Reflection #{$c}"],
                [
                    'title_bn' => "সকালের আলোচনা #{$c}",
                    'description' => 'Scheduled live educational program.',
                    'program_type' => 'live',
                    'starts_at' => $now->copy()->subHours(1)->toDateTimeString(),
                    'ends_at' => $now->copy()->addHours(2)->toDateTimeString(),
                    'status' => 'scheduled',
                    'created_by' => $contentMgr->getKey(),
                    'created_at' => $now->copy()->subDay()->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]
            );
            $channels[] = $chId;
        }
        $ctx->entities['channels'] = $channels;

        // 2. Advertising Ecosystem (Agencies, Advertisers, Campaigns, Delivery Tokens/Events, Invoices)
        $agencyId = $ctx->deterministicUuid('ad-agency:dhaka-digital');
        DB::table('ad_agencies')->updateOrInsert(
            ['id' => $agencyId],
            [
                'name' => 'Dhaka Crescent Media Agency',
                'contact_email' => 'media@dhakacrescent.example.test',
                'status' => 'active',
                'created_by' => $marketingLead->getKey(),
                'created_at' => $now->copy()->subDays(60)->toDateTimeString(),
                'updated_at' => $now->toDateTimeString(),
            ]
        );
        $ctx->track('ad_agencies', $agencyId, 'advertising');

        $advertisers = [
            ['Bengal Halal Foods Ltd.', 'ads@bengalhalal.example.test'],
            ['Al-Falah Islamic Books', 'marketing@alfalahbooks.example.test'],
            ['Padma EdTech Bangladesh', 'growth@padmaedtech.example.test'],
        ];
        $adCampaignIds = [];
        $periodStart = $ctx->asOfDhaka->copy()->startOfMonth()->toDateString();
        $periodEnd = $ctx->asOfDhaka->copy()->endOfMonth()->toDateString();

        foreach ($advertisers as $idx => [$advName, $advEmail]) {
            $advId = $ctx->deterministicUuid("advertiser:{$idx}");
            DB::table('ad_advertisers')->updateOrInsert(
                ['id' => $advId],
                [
                    'agency_id' => $agencyId,
                    'name' => $advName,
                    'billing_email' => $advEmail,
                    'currency' => 'BDT',
                    'status' => 'active',
                    'created_by' => $marketingLead->getKey(),
                    'created_at' => $now->copy()->subDays(45)->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]
            );
            $ctx->track('ad_advertisers', $advId, 'advertising');

            $campId = $ctx->deterministicUuid("ad-campaign:{$idx}");
            $status = $idx === 2 ? 'paused' : 'active';
            DB::table('ad_display_campaigns')->updateOrInsert(
                ['id' => $campId],
                [
                    'advertiser_id' => $advId,
                    'name' => "{$advName} — Seasonal Campaign",
                    'format' => $idx === 0 ? 'banner' : 'preroll',
                    'budget_minor' => 25000000, // 250,000 BDT
                    'daily_budget_minor' => 1000000,
                    'cpm_minor' => 15000, // 150 BDT CPM
                    'currency' => 'BDT',
                    'pacing_mode' => 'even',
                    'frequency_cap_per_day' => 3,
                    'consent_required' => 1,
                    'status' => $status,
                    'created_by' => $marketingLead->getKey(),
                    'approved_by' => $financeChecker->getKey(),
                    'approved_at' => $now->copy()->subDays(25)->toDateTimeString(),
                    'created_at' => $now->copy()->subDays(25)->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]
            );
            $ctx->track('ad_display_campaigns', $campId, 'advertising');
            $adCampaignIds[] = $campId;

            // Ad Invoice & uniquely allocated verified delivery events
            $invId = $ctx->deterministicUuid("ad-invoice:{$idx}:{$periodStart}");
            $invNumber = sprintf('INV-AD-%s-%03d', $ctx->asOfDhaka->format('Ym'), $idx + 1);
            $isPaid = $idx === 0;
            $impressions = $customers !== [] ? 10 : 0;
            $amountMinor = (int) round(($impressions / 1000) * 15000) + 150000;

            $existingInv = DB::table('ad_invoices')->where('invoice_number', $invNumber)->first();
            if (! $existingInv) {
                DB::table('ad_invoices')->insert([
                    'id' => $invId,
                    'advertiser_id' => $advId,
                    'campaign_id' => $campId,
                    'billing_period_start' => $periodStart,
                    'billing_period_end' => $periodEnd,
                    'invoice_number' => $invNumber,
                    'amount_minor' => $amountMinor,
                    'verified_impressions' => $impressions,
                    'verified_clicks' => (int) max($impressions > 0 ? 1 : 0, floor($impressions * 0.1)),
                    'verified_completions' => (int) max($impressions > 0 ? 1 : 0, floor($impressions * 0.7)),
                    'currency' => 'BDT',
                    'status' => $isPaid ? 'paid' : 'issued',
                    'paid_at' => $isPaid ? $now->copy()->subDays(2)->toDateTimeString() : null,
                    'paid_by' => $isPaid ? $financeChecker->getKey() : null,
                    'payment_reference' => $isPaid ? "BANK-AD-{$invNumber}" : null,
                    'created_by' => $marketingLead->getKey(),
                    'created_at' => $now->copy()->subDays(5)->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]);
                $ctx->track('ad_invoices', $invId, 'advertising');
            } else {
                $invId = (string) $existingInv->id;
            }

            if ($customers !== []) {
                for ($e = 0; $e < 10; $e++) {
                    $uid = $customers[$e % count($customers)]['user']->getKey();
                    $tokId = $ctx->deterministicUuid("ad-tok:{$idx}:{$e}");
                    DB::table('ad_delivery_tokens')->updateOrInsert(
                        ['id' => $tokId],
                        [
                            'campaign_id' => $campId,
                            'user_id' => $uid,
                            'ip_hash' => hash('sha256', "103.10.{$idx}.{$e}"),
                            'issued_at' => $now->copy()->subDays(3)->toDateTimeString(),
                            'expires_at' => $now->copy()->subDays(3)->addHours(2)->toDateTimeString(),
                            'created_at' => $now->copy()->subDays(3)->toDateTimeString(),
                            'updated_at' => $now->toDateTimeString(),
                        ]
                    );
                    $evId = $ctx->deterministicUuid("ad-ev:{$idx}:{$e}:imp");
                    DB::table('ad_delivery_events')->updateOrInsert(
                        ['id' => $evId],
                        [
                            'campaign_id' => $campId,
                            'delivery_id' => $tokId,
                            'event_type' => 'impression',
                            'user_id' => $uid,
                            'consent_verified' => 1,
                            'ad_invoice_id' => $invId,
                            'occurred_at' => $now->copy()->subDays(3)->toDateTimeString(),
                            'created_at' => $now->copy()->subDays(3)->toDateTimeString(),
                            'updated_at' => $now->toDateTimeString(),
                        ]
                    );
                }
            }
        }
        $ctx->entities['ad_campaigns'] = $adCampaignIds;

        // 3. Marketing Coupons & Redemptions
        $couponCode = "DEMO20";
        $couponId = DB::table('coupons')->where('code', $couponCode)->value('id');
        if (! $couponId) {
            $couponId = (int) DB::table('coupons')->insertGetId([
                'code' => $couponCode,
                'description' => '20% off Standard Monthly demo promotion.',
                'start_date' => $ctx->asOfDhaka->copy()->subDays(30)->toDateString(),
                'expire_date' => $ctx->asOfDhaka->copy()->addDays(60)->toDateString(),
                'discount_type' => 'percentage',
                'discount' => 20.00,
                'max_redemptions' => 500,
                'per_user_limit' => 1,
                'status' => 1,
                'created_by' => $marketingLead->getKey(),
                'created_at' => $now->copy()->subDays(30)->toDateTimeString(),
                'updated_at' => $now->toDateTimeString(),
            ]);
            $ctx->track('coupons', $couponId, 'marketing');
        }

        $ctx->entities['coupons'] = [['id' => $couponId, 'code' => $couponCode]];

        if (Schema::hasTable('coupon_subscription_plan')) {
            $paidPlanIds = DB::table('plan')->where('price', '>', 0)->pluck('id');
            foreach ($paidPlanIds as $paidPlanId) {
                DB::table('coupon_subscription_plan')->updateOrInsert(
                    ['coupon_id' => $couponId, 'subscription_plan_id' => $paidPlanId],
                    []
                );
            }
        }

        $subs = $ctx->entities['subscriptions'] ?? [];
        foreach (array_slice($subs, 0, min(5, count($subs))) as $idx => $sub) {
            $tok = $ctx->deterministicUuid("coupon-res:{$sub['id']}");
            DB::table('subscription_coupon_reservations')->updateOrInsert(
                ['token' => $tok],
                [
                    'coupon_id' => $couponId,
                    'user_id' => $sub['user_id'],
                    'provider' => 'sslcommerz',
                    'provider_reference' => "SSL-COUPON-{$sub['id']}",
                    'status' => 'redeemed',
                    'expires_at' => $sub['start_at']->copy()->addHour()->toDateTimeString(),
                    'redeemed_at' => $sub['start_at']->toDateTimeString(),
                    'subscription_id' => $sub['id'],
                    'created_at' => $sub['start_at']->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]
            );
        }

        // 4. Support Tickets tied to actual Playback Errors, Refunds & PPV Rentals
        $errors = $ctx->entities['playback_errors'] ?? [];
        $refunds = $ctx->entities['refunds'] ?? [];
        $ticketCount = min($cfg['tickets'], max(6, count($customers)));

        $ticketIds = [];
        for ($t = 0; $t < $ticketCount; $t++) {
            $cust = $customers[$t % count($customers)];
            $uid = $cust['user']->getKey();
            $pubId = $ctx->deterministicUuid("ticket:{$t}");
            $created = $now->copy()->subDays(1 + ($t % 14));

            if ($t < count($errors)) {
                $cat = 'playback_error';
                $subject = 'Playback manifest timeout during evening stream';
                $desc = "Customer experienced playback error on session {$errors[$t]['session_id']} for content {$errors[$t]['content_id']}.";
                $uid = $errors[$t]['user_id'];
            } elseif ($t === count($errors) && $refunds !== []) {
                $cat = 'refund';
                $subject = 'Refund status inquiry for subscription payment';
                $desc = "Inquiry regarding refund for verified payment #{$refunds[0]['vp_id']}.";
            } else {
                $cat = match ($t % 4) {
                    0 => 'payment_failure',
                    1 => 'buffering',
                    2 => 'subtitle',
                    default => 'account_access',
                };
                $subject = "Support inquiry: {$cat} (#{$t})";
                $desc = "Synthetic customer support ticket for {$cat} workflow demonstration.";
            }

            $status = match ($t % 4) {
                0 => 'open',
                1 => 'in_progress',
                2 => 'resolved',
                default => 'escalated',
            };

            DB::table('support_tickets')->updateOrInsert(
                ['public_id' => $pubId],
                [
                    'customer_id' => $uid,
                    'created_by' => $uid,
                    'assigned_to' => $supportAgent->getKey(),
                    'subject' => $subject,
                    'description' => $desc,
                    'category' => $cat,
                    'priority' => $status === 'escalated' ? 'urgent' : 'normal',
                    'status' => $status,
                    'first_response_due_at' => $created->copy()->addHours(2)->toDateTimeString(),
                    'resolution_due_at' => $created->copy()->addHours(24)->toDateTimeString(),
                    'first_response_at' => $status !== 'open' ? $created->copy()->addMinutes(45)->toDateTimeString() : null,
                    'resolved_at' => $status === 'resolved' ? $created->copy()->addHours(6)->toDateTimeString() : null,
                    'created_at' => $created->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]
            );
            $ticketRowId = DB::table('support_tickets')->where('public_id', $pubId)->value('id');
            if ($ticketRowId) {
                $ticketIds[] = (int) $ticketRowId;
            }
            $ctx->track('support_tickets', $pubId, 'support');
        }
        $ctx->entities['tickets'] = $ticketIds;
    }
}
