<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class DemoCustomerAndSubscriptionSeeder
{
    public function run(DemoContext $ctx): void
    {
        $cfg = $ctx->profileConfig();
        $now = $ctx->asOfUtc;
        $admin = $ctx->entities['admin'];

        // 1. Subscription Plans (BDT synthetic demo prices)
        $planDefs = [
            ['demo-free', 'Free Tier', 0, 'month', 1, 0, 1, 1, '480p'],
            ['demo-basic', 'Basic Monthly', 199, 'month', 1, 1, 1, 2, '720p'],
            ['demo-monthly', 'Standard Monthly', 399, 'month', 1, 2, 2, 3, '1080p'],
            ['demo-family', 'Family Monthly', 799, 'month', 1, 3, 4, 5, '4K'],
            ['demo-quarterly', 'Standard Quarterly', 999, 'month', 3, 2, 2, 3, '1080p'],
            ['demo-annual', 'Annual Saver', 3499, 'year', 1, 3, 4, 5, '4K'],
        ];

        $plans = [];
        foreach ($planDefs as [$slug, $name, $price, $durUnit, $durVal, $level, $devLimit, $profLimit, $maxQual]) {
            $existing = DB::table('plan')->where('identifier', $slug)->first();
            if (! $existing) {
                DB::table('plan')->insert([
                    'public_id' => $ctx->deterministicUuid("plan:{$slug}"),
                    'identifier' => $slug,
                    'name' => $name,
                    'price' => $price,
                    'total_price' => $price,
                    'duration' => $durUnit,
                    'duration_value' => $durVal,
                    'level' => $level,
                    'status' => 1,
                    'description' => "Synthetic demo {$name} plan (BDT).",
                    'created_by' => $admin->getKey(),
                    'updated_by' => $admin->getKey(),
                    'created_at' => $now->copy()->subDays(180)->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]);
            }
            $planId = (int) DB::table('plan')->where('identifier', $slug)->value('id');
            if (! $existing) {
                $ctx->track('plan', $planId, 'plan');
            }
            $plans[$slug] = ['id' => $planId, 'name' => $name, 'price' => $price, 'level' => $level, 'duration_days' => $durUnit === 'year' ? 365 : ($durVal * 30)];

            $limMap = [
                'ads' => [$price === 0 ? 1 : 0, null],
                'device-limit' => [1, (string) $devLimit],
                'profile-limit' => [1, (string) $profLimit],
                'max-video-quality' => [1, $maxQual],
            ];
            foreach ($limMap as $limSlug => [$val, $limit]) {
                $limId = DB::table('planlimitation')->where('slug', $limSlug)->value('id');
                if ($limId) {
                    $existingMapId = DB::table('planlimitation_mapping')
                        ->where('plan_id', $planId)
                        ->where('planlimitation_id', $limId)
                        ->where('limitation_slug', $limSlug)
                        ->value('id');
                    if (! $existingMapId) {
                        $existingMapId = DB::table('planlimitation_mapping')->insertGetId([
                            'plan_id' => $planId,
                            'planlimitation_id' => $limId,
                            'limitation_slug' => $limSlug,
                            'limitation_value' => $val,
                            'limit' => $limit,
                            'created_at' => $now->toDateTimeString(),
                            'updated_at' => $now->toDateTimeString(),
                        ]);
                        $ctx->track('planlimitation_mapping', (string) $existingMapId, 'plan');
                    }
                }
            }
        }
        $ctx->entities['plans'] = $plans;

        // 2. Named Scenario Customers + Cohort Population
        $namedCustomers = [
            'subscriber' => ['demo.subscriber@example.test', 'Amina', 'Rahman', 'active_paid'],
            'family' => ['demo.family@example.test', 'Mahfuz', 'Chowdhury', 'active_family'],
            'trial_converted' => ['demo.trial.converted@example.test', 'Tasnim', 'Haque', 'trial_converted'],
            'trial_active' => ['demo.trial.active@example.test', 'Nabil', 'Karim', 'trial_active'],
            'renewed' => ['demo.renewed@example.test', 'Sabbir', 'Ahmed', 'early_renewed'],
            'churned' => ['demo.churned@example.test', 'Rashed', 'Miah', 'expired'],
            'complimentary' => ['demo.complimentary@example.test', 'Humayra', 'Begum', 'complimentary'],
            'refunded' => ['demo.refunded@example.test', 'Tanvir', 'Islam', 'refunded'],
            'ppv_buyer' => ['demo.ppv@example.test', 'Sharmin', 'Sultana', 'ppv_only'],
            'banned' => ['demo.banned@example.test', 'Blocked', 'Account', 'banned'],
        ];

        $customers = [];
        $profiles = [];
        $subscriptions = [];
        $paidPlanSlugs = ['demo-basic', 'demo-monthly', 'demo-family', 'demo-quarterly', 'demo-annual'];

        $totalCustomers = max(count($namedCustomers), $cfg['customers']);
        for ($i = 1; $i <= $totalCustomers; $i++) {
            if ($i <= count($namedCustomers)) {
                $keys = array_keys($namedCustomers);
                $nKey = $keys[$i - 1];
                [$email, $first, $last, $segment] = $namedCustomers[$nKey];
            } else {
                $nKey = "cust_{$i}";
                $email = sprintf('demo.customer.%04d@example.test', $i);
                $first = $ctx->faker->firstName();
                $last = $ctx->faker->lastName();
                $segment = match ($i % 10) {
                    0, 1, 2, 3 => 'active_paid',
                    4 => 'early_renewed',
                    5 => 'trial_active',
                    6 => 'expired',
                    7 => 'complimentary',
                    8 => 'ppv_only',
                    default => 'free_registered',
                };
            }

            $regDaysAgo = min($ctx->entities['days'], 5 + (($i * 3) % max(10, $ctx->entities['days'])));
            if (in_array($segment, ['expired', 'refunded'], true)) {
                $regDaysAgo = max($regDaysAgo, 50);
            }
            $regAt = $now->copy()->subDays($regDaysAgo);
            $user = User::withTrashed()->where('email', $email)->first();
            if (! $user) {
                $user = User::query()->create([
                    'username' => 'local-demo:'.$email,
                    'first_name' => $first,
                    'last_name' => $last,
                    'email' => $email,
                    'password' => Hash::make($ctx->password),
                    'user_type' => 'user',
                    'status' => $segment === 'banned' ? 0 : 1,
                    'is_banned' => $segment === 'banned' ? 1 : 0,
                    'is_subscribe' => in_array($segment, ['active_paid', 'active_family', 'trial_converted', 'trial_active', 'early_renewed', 'complimentary'], true) ? 1 : 0,
                    'email_verified_at' => $regAt,
                    'created_at' => $regAt,
                    'updated_at' => $now,
                ]);
                $ctx->track('users', $user->getKey(), $segment);
            }
            $customers[$nKey] = ['user' => $user, 'segment' => $segment, 'registered_at' => $regAt];

            // Household profiles (adult + optional kids)
            $pName = "{$first} Profile";
            $existingProfId = DB::table('user_multi_profiles')->where('user_id', $user->getKey())->where('name', $pName)->value('id');
            if (! $existingProfId) {
                $existingProfId = DB::table('user_multi_profiles')->insertGetId([
                    'user_id' => $user->getKey(),
                    'name' => $pName,
                    'is_child_profile' => 0,
                    'created_at' => $regAt->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]);
                $ctx->track('user_multi_profiles', $existingProfId, 'profile');
            }
            $profiles[$user->getKey()] = (int) $existingProfId;

            if ($segment === 'active_family') {
                $kidId = DB::table('user_multi_profiles')->where('user_id', $user->getKey())->where('name', 'Kids Profile')->value('id');
                if (! $kidId) {
                    $kidId = DB::table('user_multi_profiles')->insertGetId([
                        'user_id' => $user->getKey(),
                        'name' => 'Kids Profile',
                        'is_child_profile' => 1,
                        'created_at' => $regAt->toDateTimeString(),
                        'updated_at' => $now->toDateTimeString(),
                    ]);
                    $ctx->track('user_multi_profiles', $kidId, 'kids_profile');
                }
            }

            // Analytics & Marketing Consents (most consent true, ~10% analytics revoked for consent testing)
            if (Schema::hasTable('marketing_consents')) {
                DB::table('marketing_consents')->updateOrInsert(
                    ['user_id' => $user->getKey(), 'channel' => 'analytics'],
                    [
                        'consented' => ($i % 15 === 0) ? 0 : 1,
                        'consented_at' => $regAt->toDateTimeString(),
                        'source' => 'demo_onboarding',
                        'created_at' => $regAt->toDateTimeString(),
                        'updated_at' => $now->toDateTimeString(),
                    ]
                );
            }

            // Subscriptions per segment
            $planSlug = $segment === 'active_family' ? 'demo-family' : $paidPlanSlugs[$i % count($paidPlanSlugs)];
            $plan = $plans[$planSlug];

            if (in_array($segment, ['active_paid', 'active_family', 'trial_converted', 'early_renewed', 'expired', 'refunded'], true)) {
                $isExpired = $segment === 'expired' || $segment === 'refunded';
                $startAt = $isExpired ? $now->copy()->subDays(45) : $now->copy()->subDays(min($regDaysAgo, 10));
                $endAt = $isExpired ? $now->copy()->subDays(15) : $startAt->copy()->addDays($plan['duration_days']);
                $subIdent = "demo-sub-{$ctx->datasetId}-{$user->getKey()}-1";

                $existingSubId = DB::table('subscriptions')->where('identifier', $subIdent)->where('user_id', $user->getKey())->value('id');
                $subPayload = [
                    'plan_id' => $plan['id'],
                    'user_id' => $user->getKey(),
                    'start_date' => $startAt->toDateTimeString(),
                    'end_date' => $endAt->toDateTimeString(),
                    'status' => $isExpired ? 'expired' : 'active',
                    'is_trial' => 0,
                    'is_manual' => 0,
                    'amount' => $plan['price'],
                    'total_amount' => $plan['price'],
                    'tax_amount' => 0,
                    'name' => $plan['name'],
                    'identifier' => $subIdent,
                    'type' => 'subscription',
                    'duration' => 1,
                    'level' => $plan['level'],
                    'plan_type' => json_encode(['demo' => true, 'plan_id' => $plan['id']]),
                    'created_at' => $startAt->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ];
                if ($existingSubId) {
                    $subId = (int) $existingSubId;
                } else {
                    $subId = (int) DB::table('subscriptions')->insertGetId($subPayload);
                    $ctx->track('subscriptions', $subId, $segment);
                }

                $subscriptions[] = [
                    'id' => $subId,
                    'user_id' => $user->getKey(),
                    'plan_id' => $plan['id'],
                    'amount_minor' => $plan['price'] * 100,
                    'start_at' => $startAt,
                    'end_at' => $endAt,
                    'segment' => $segment,
                    'is_paid' => true,
                ];

                // Early prepaid renewal creates a second queued/extended subscription period
                if ($segment === 'early_renewed') {
                    $subIdent2 = "demo-sub-{$ctx->datasetId}-{$user->getKey()}-2";
                    $start2 = $endAt->copy();
                    $end2 = $start2->copy()->addDays($plan['duration_days']);
                    $existingSub2 = DB::table('subscriptions')->where('identifier', $subIdent2)->value('id');
                    $sub2Payload = array_merge($subPayload, [
                        'identifier' => $subIdent2,
                        'start_date' => $start2->toDateTimeString(),
                        'end_date' => $end2->toDateTimeString(),
                        'status' => 'active',
                        'created_at' => $now->copy()->subDays(2)->toDateTimeString(),
                    ]);
                    if (! $existingSub2) {
                        $existingSub2 = (int) DB::table('subscriptions')->insertGetId($sub2Payload);
                        $ctx->track('subscriptions', $existingSub2, 'early_renewed_period2');
                    }
                    $subscriptions[] = [
                        'id' => (int) $existingSub2,
                        'user_id' => $user->getKey(),
                        'plan_id' => $plan['id'],
                        'amount_minor' => $plan['price'] * 100,
                        'start_at' => $now->copy()->subDays(2),
                        'end_at' => $end2,
                        'segment' => 'early_renewed',
                        'is_paid' => true,
                    ];
                }
            } elseif ($segment === 'trial_active') {
                $subIdent = "demo-trial-{$ctx->datasetId}-{$user->getKey()}";
                $existingSubId = DB::table('subscriptions')->where('identifier', $subIdent)->value('id');
                $subPayload = [
                    'plan_id' => $plans['demo-monthly']['id'],
                    'user_id' => $user->getKey(),
                    'start_date' => $now->copy()->subDays(3)->toDateTimeString(),
                    'end_date' => $now->copy()->addDays(4)->toDateTimeString(),
                    'status' => 'active',
                    'is_trial' => 1,
                    'is_manual' => 0,
                    'amount' => 0,
                    'total_amount' => 0,
                    'name' => 'Standard Monthly (7-Day Trial)',
                    'identifier' => $subIdent,
                    'type' => 'subscription',
                    'duration' => 7,
                    'level' => 2,
                    'created_at' => $now->copy()->subDays(3)->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ];
                if (! $existingSubId) {
                    $existingSubId = (int) DB::table('subscriptions')->insertGetId($subPayload);
                    $ctx->track('subscriptions', $existingSubId, 'trial_active');
                }
            } elseif ($segment === 'complimentary') {
                // Governed complimentary entitlement (NO fabricated payment!)
                $subIdent = "demo-gov-{$ctx->datasetId}-{$user->getKey()}";
                $existingSubId = DB::table('subscriptions')->where('identifier', $subIdent)->value('id');
                $subPayload = [
                    'plan_id' => $plans['demo-monthly']['id'],
                    'user_id' => $user->getKey(),
                    'start_date' => $now->copy()->subDays(5)->toDateTimeString(),
                    'end_date' => $now->copy()->addDays(25)->toDateTimeString(),
                    'status' => 'active',
                    'is_trial' => 0,
                    'is_manual' => 1,
                    'payment_id' => "governed:demo-{$user->getKey()}",
                    'amount' => 0,
                    'total_amount' => 0,
                    'name' => 'Complimentary Access',
                    'identifier' => $subIdent,
                    'type' => 'subscription',
                    'duration' => 30,
                    'level' => 2,
                    'created_at' => $now->copy()->subDays(5)->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ];
                if (! $existingSubId) {
                    $existingSubId = (int) DB::table('subscriptions')->insertGetId($subPayload);
                    $ctx->track('subscriptions', $existingSubId, 'complimentary');
                }
                DB::table('governed_entitlement_periods')->updateOrInsert(
                    ['user_id' => $user->getKey(), 'subscription_id' => $existingSubId],
                    [
                        'id' => DB::table('governed_entitlement_periods')->where('user_id', $user->getKey())->where('subscription_id', $existingSubId)->value('id') ?? $ctx->deterministicUuid("gov-period:{$user->getKey()}:{$existingSubId}"),
                        'adjustment_id' => DB::table('governed_entitlement_periods')->where('user_id', $user->getKey())->where('subscription_id', $existingSubId)->value('adjustment_id') ?? $ctx->deterministicUuid("gov-adj:{$user->getKey()}:{$existingSubId}"),
                        'grant_type' => 'complimentary',
                        'duration_seconds' => 30 * 86400,
                        'period_start_at' => $now->copy()->subDays(5)->toDateTimeString(),
                        'period_end_at' => $now->copy()->addDays(25)->toDateTimeString(),
                        'created_at' => $now->copy()->subDays(5)->toDateTimeString(),
                        'updated_at' => $now->toDateTimeString(),
                    ]
                );
            }
        }

        $ctx->entities['customers'] = $customers;
        $ctx->entities['profiles'] = $profiles;
        $ctx->entities['subscriptions'] = $subscriptions;
    }
}
