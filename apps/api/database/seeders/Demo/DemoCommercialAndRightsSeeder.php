<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class DemoCommercialAndRightsSeeder
{
    public function run(DemoContext $ctx): void
    {
        $now = $ctx->asOfUtc;
        $commercialLead = $ctx->entities['staff']['commercial_lead'];
        $financeChecker = $ctx->entities['staff']['finance_checker'];

        // 1. Fictional Bangladesh & International Licensors
        $licensors = [
            ['Padma Islamic Media Studio', 'BD', 'licensing@padmastudio.example.test'],
            ['Dhaka Heritage Documentaries', 'BD', 'rights@dhakaheritage.example.test'],
            ['Crescent Animation House', 'BD', 'contracts@crescentanim.example.test'],
            ['Andalus Educational Films', 'MY', 'partners@andalusfilms.example.test'],
            ['Samarkand Cultural Archive', 'TR', 'legal@samarkandarchive.example.test'],
        ];
        $licensorIds = [];
        foreach ($licensors as $idx => [$name, $country, $email]) {
            $id = DB::table('content_acquisition_licensors')->where('primary_contact_email', $email)->value('id')
                ?: $ctx->deterministicUuid("licensor:{$idx}");
            DB::table('content_acquisition_licensors')->updateOrInsert(
                ['primary_contact_email' => $email],
                [
                    'id' => $id,
                    'legal_name' => "{$name} Ltd.",
                    'display_name' => $name,
                    'country_code' => $country,
                    'primary_contact_name' => "Representative {$idx}",
                    'status' => 'active',
                    'created_by' => $commercialLead->getKey(),
                    'created_at' => $now->copy()->subDays(90)->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]
            );
            $licensorIds[] = $id;
            $ctx->track('content_acquisition_licensors', $id, 'commercial');
        }
        $ctx->entities['licensors'] = $licensorIds;

        // 2. Rights Contracts, License Windows & Territories for Seeded Movies
        $movies = $ctx->entities['movies'] ?? [];
        $royaltyRuleIds = [];
        foreach ($movies as $idx => $movie) {
            $licensorId = $licensorIds[$idx % count($licensorIds)];
            $contractRef = sprintf('DEMO-CTR-%04d', $idx + 1);

            // Vary license window: mostly active, some expiring in 15 days, one expired (unpublished)
            $starts = $ctx->asOfDhaka->copy()->subDays(120)->toDateString();
            $ends = ! $movie['is_published']
                ? $ctx->asOfDhaka->copy()->subDays(3)->toDateString()
                : ($idx % 7 === 0 ? $ctx->asOfDhaka->copy()->addDays(15)->toDateString() : $ctx->asOfDhaka->copy()->addDays(240)->toDateString());

            $existingContractId = DB::table('content_rights_contracts')->where('contract_reference', $contractRef)->value('id');
            $cPayload = [
                'content_type' => 'movie',
                'content_id' => $movie['id'],
                'licensor' => $licensors[$idx % count($licensors)][0],
                'contract_reference' => $contractRef,
                'rights_start_date' => $starts,
                'rights_end_date' => $ends,
                'territory_codes' => json_encode(['BD']),
                'created_by' => $commercialLead->getKey(),
                'created_at' => $now->copy()->subDays(120)->toDateTimeString(),
                'updated_at' => $now->toDateTimeString(),
            ];
            if ($existingContractId) {
                DB::table('content_rights_contracts')->where('id', $existingContractId)->update($cPayload);
            } else {
                $existingContractId = DB::table('content_rights_contracts')->insertGetId($cPayload);
                $ctx->track('content_rights_contracts', $existingContractId, 'rights');
            }

            if (Schema::hasTable('content_license_windows')) {
                DB::table('content_license_windows')->updateOrInsert(
                    ['content_type' => 'movie', 'content_id' => $movie['id']],
                    [
                        'starts_at' => $starts.' 00:00:00',
                        'ends_at' => $ends.' 23:59:59',
                        'created_by' => $commercialLead->getKey(),
                        'created_at' => $now->copy()->subDays(120)->toDateTimeString(),
                        'updated_at' => $now->toDateTimeString(),
                    ]
                );
            }

            if (Schema::hasTable('content_license_territories')) {
                DB::table('content_license_territories')->updateOrInsert(
                    ['content_type' => 'movie', 'content_id' => $movie['id'], 'country_code' => 'BD'],
                    [
                        'created_by' => $commercialLead->getKey(),
                        'created_at' => $now->copy()->subDays(120)->toDateTimeString(),
                        'updated_at' => $now->toDateTimeString(),
                    ]
                );
            }

            // Royalty rules for first 10 movies (percentage, fixed_fee, minimum_guarantee)
            if ($idx < 10) {
                $ruleId = $ctx->deterministicUuid("royalty-rule:{$idx}");
                $model = $idx % 3 === 0 ? 'minimum_guarantee' : ($idx % 2 === 0 ? 'fixed_fee' : 'percentage');
                DB::table('royalty_rules')->updateOrInsert(
                    ['id' => $ruleId],
                    [
                        'partner_id' => $licensorId,
                        'content_type' => 'movie',
                        'content_id' => 0, // numeric legacy column; scope stored in statements
                        'rule_version' => 1,
                        'licensing_model' => $model,
                        'percentage_bps' => $model === 'fixed_fee' ? 0 : 2500, // 25% demo rate
                        'fixed_fee_minor' => $model === 'fixed_fee' ? 5000000 : 0, // 50,000 BDT
                        'minimum_guarantee_minor' => $model === 'minimum_guarantee' ? 3000000 : 0, // 30,000 BDT
                        'currency' => 'BDT',
                        'allocation_rule' => 'qualified_watch_time',
                        'revenue_source' => $movie['is_ppv'] ? 'ppv' : 'subscription',
                        'allocation_weight_bps' => 1000,
                        'effective_from' => $starts,
                        'effective_to' => $ends,
                        'status' => 'approved',
                        'created_by' => $commercialLead->getKey(),
                        'approved_by' => $financeChecker->getKey(),
                        'approved_at' => $now->copy()->subDays(100)->toDateTimeString(),
                        'created_at' => $now->copy()->subDays(100)->toDateTimeString(),
                        'updated_at' => $now->toDateTimeString(),
                    ]
                );
                $ctx->track('royalty_rules', $ruleId, 'royalty');
                $royaltyRuleIds[] = ['id' => $ruleId, 'partner_id' => $licensorId, 'movie' => $movie, 'model' => $model];
            }
        }
        $ctx->entities['royalty_rules'] = $royaltyRuleIds;
    }
}
