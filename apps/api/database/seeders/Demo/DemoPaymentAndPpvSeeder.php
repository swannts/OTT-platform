<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DemoPaymentAndPpvSeeder
{
    public function run(DemoContext $ctx): void
    {
        $now = $ctx->asOfUtc;
        $financeMaker = $ctx->entities['staff']['finance_maker'];
        $financeChecker = $ctx->entities['staff']['finance_checker'];
        $subscriptions = $ctx->entities['subscriptions'] ?? [];

        $verifiedPayments = [];
        $refunds = [];

        // 1. Authoritative SSLCOMMERZ Subscription Payments (purchase_id = plan.id, fulfillment_id = subscription.id)
        foreach ($subscriptions as $idx => $sub) {
            if (! ($sub['is_paid'] ?? false) || (int) $sub['amount_minor'] <= 0) {
                continue;
            }
            $ref = sprintf('SSL-DEMO-SUB-%s-%05d', $ctx->seed, $sub['id']);
            $fulfilledAt = $sub['start_at']->toDateTimeString();

            $existingVp = DB::table('verified_payments')
                ->where('gateway', 'sslcommerz')
                ->where('provider_reference', $ref)
                ->first();

            if (! $existingVp) {
                $vpId = (int) DB::table('verified_payments')->insertGetId([
                    'gateway' => 'sslcommerz',
                    'provider_reference' => $ref,
                    'user_id' => $sub['user_id'],
                    'purchase_type' => 'subscription',
                    'purchase_id' => $sub['plan_id'], // authoritative plan.id!
                    'amount_minor' => $sub['amount_minor'],
                    'currency' => 'BDT',
                    'fulfillment_type' => 'subscription',
                    'fulfillment_id' => $sub['id'],
                    'fulfilled_at' => $fulfilledAt,
                    'bank_tran_id' => "BANK-{$ref}",
                    'val_id' => "VAL-{$ref}",
                    'risk_level' => 0,
                    'card_type' => $idx % 2 === 0 ? 'BKASH-BKash' : 'VISA-Dutch Bangla',
                    'gateway_metadata' => json_encode(['demo_fixture' => true, 'dataset_id' => $ctx->datasetId, 'environment' => 'sandbox']),
                    'created_at' => $fulfilledAt,
                    'updated_at' => $fulfilledAt,
                ]);
                $ctx->track('verified_payments', $vpId, 'sslcommerz_sub');
            } else {
                $vpId = (int) $existingVp->id;
            }

            $verifiedPayments[] = [
                'id' => $vpId,
                'ref' => $ref,
                'user_id' => $sub['user_id'],
                'purchase_type' => 'subscription',
                'amount_minor' => $sub['amount_minor'],
                'fulfilled_at' => $sub['start_at'],
                'segment' => $sub['segment'],
            ];

            $existingEvt = DB::table('payment_provider_events')
                ->where('gateway', 'sslcommerz')
                ->where('event_id', "EVT-{$ref}")
                ->value('id');
            if (! $existingEvt) {
                $existingEvt = (int) DB::table('payment_provider_events')->insertGetId([
                    'gateway' => 'sslcommerz',
                    'event_id' => "EVT-{$ref}",
                    'event_type' => 'payment.succeeded',
                    'provider_reference' => $ref,
                    'payload_sha256' => hash('sha256', $ref),
                    'status' => 'processed',
                    'attempts' => 1,
                    'processed_at' => $fulfilledAt,
                    'created_at' => $fulfilledAt,
                    'updated_at' => $fulfilledAt,
                ]);
                $ctx->track('payment_provider_events', $existingEvt, 'sslcommerz_event');
            }

            // Seed executed refund for 'refunded' segment (maker != checker)
            if ($sub['segment'] === 'refunded') {
                $idem = $ctx->deterministicUuid("refund:{$vpId}");
                $execAt = $sub['start_at']->copy()->addDays(2)->toDateTimeString();
                $existingRefundId = DB::table('refund_requests')->where('idempotency_key', $idem)->value('id');
                if (! $existingRefundId) {
                    $existingRefundId = (int) DB::table('refund_requests')->insertGetId([
                        'verified_payment_id' => $vpId,
                        'amount_minor' => $sub['amount_minor'],
                        'currency' => 'BDT',
                        'reason' => 'Customer requested refund within policy window.',
                        'status' => 'executed',
                        'idempotency_key' => $idem,
                        'requested_by' => $financeMaker->getKey(),
                        'reviewed_by' => $financeChecker->getKey(),
                        'reviewed_at' => $execAt,
                        'executed_at' => $execAt,
                        'provider_refund_id' => "REF-{$ref}",
                        'provider_refund_gateway' => 'sslcommerz',
                        'provider_refund_environment' => 'sandbox',
                        'revoke_entitlement' => 1,
                        'created_at' => $execAt,
                        'updated_at' => $execAt,
                    ]);
                    $ctx->track('refund_requests', $existingRefundId, 'refund_executed');
                }
                $refunds[] = ['vp_id' => $vpId, 'amount_minor' => $sub['amount_minor'], 'executed_at' => $sub['start_at']->copy()->addDays(2)];
            }
        }

        // Failed payment attempt followed by retry scenario
        $failedRef = sprintf('SSL-DEMO-FAIL-%s-001', $ctx->seed);
        DB::table('payment_provider_events')->updateOrInsert(
            ['gateway' => 'sslcommerz', 'event_id' => "EVT-{$failedRef}"],
            [
                'event_type' => 'payment.failed',
                'provider_reference' => $failedRef,
                'payload_sha256' => hash('sha256', $failedRef),
                'status' => 'failed',
                'attempts' => 2,
                'failure_code' => 'INSUFFICIENT_BALANCE',
                'created_at' => $now->copy()->subDays(4)->toDateTimeString(),
                'updated_at' => $now->copy()->subDays(4)->toDateTimeString(),
            ]
        );

        // 2. PPV Rentals & Payments
        $ppvMovies = array_values(array_filter($ctx->entities['movies'] ?? [], fn (array $m): bool => $m['is_ppv']));
        $customers = array_values($ctx->entities['customers'] ?? []);
        $ppvCount = min($ctx->profileConfig()['ppv'], max(1, count($customers)) * max(1, count($ppvMovies)));
        $ppvRecords = [];

        if ($ppvMovies !== [] && $customers !== []) {
            for ($p = 0; $p < $ppvCount; $p++) {
                $cust = $customers[$p % count($customers)];
                $movie = $ppvMovies[$p % count($ppvMovies)];
                $uid = $cust['user']->getKey();
                $isExpired = $p % 5 === 0;
                $boughtAt = $now->copy()->subDays($isExpired ? (3 + ($p % 18)) : (1 + ($p % 20)));
                $firstPlay = ($p % 4 === 0) ? null : $boughtAt->copy()->addHours(1);
                $expiry = $isExpired ? $boughtAt->copy()->addHours(2) : $boughtAt->copy()->addHours(48);

                $existingPpv = DB::table('pay_per_views')
                    ->where('user_id', $uid)
                    ->where('movie_id', $movie['id'])
                    ->value('id');
                if (! $existingPpv) {
                    $existingPpv = (int) DB::table('pay_per_views')->insertGetId([
                        'user_id' => $uid,
                        'movie_id' => $movie['id'],
                        'type' => 'movie',
                        'content_price' => 149.00,
                        'price' => 149.00,
                        'discount_percentage' => 0.00,
                        'first_play_date' => $firstPlay?->toDateTimeString(),
                        'view_expiry_date' => $expiry->toDateTimeString(),
                        'access_duration' => 48,
                        'available_for' => '48',
                        'created_at' => $boughtAt->toDateTimeString(),
                        'updated_at' => $now->toDateTimeString(),
                    ]);
                    $ctx->track('pay_per_views', $existingPpv, 'ppv_rental');
                }

                $ppvRef = sprintf('SSL-DEMO-PPV-%s-%05d', $ctx->seed, $existingPpv);
                $vpPpv = DB::table('verified_payments')->where('gateway', 'sslcommerz')->where('provider_reference', $ppvRef)->value('id');
                if (! $vpPpv) {
                    $vpPpv = (int) DB::table('verified_payments')->insertGetId([
                        'gateway' => 'sslcommerz',
                        'provider_reference' => $ppvRef,
                        'user_id' => $uid,
                        'purchase_type' => 'ppv',
                        'purchase_id' => (int) $existingPpv,
                        'amount_minor' => 14900,
                        'currency' => 'BDT',
                        'fulfillment_type' => 'ppv_entitlement',
                        'fulfillment_id' => (int) $existingPpv,
                        'fulfilled_at' => $boughtAt->toDateTimeString(),
                        'bank_tran_id' => "BANK-{$ppvRef}",
                        'val_id' => "VAL-{$ppvRef}",
                        'risk_level' => 0,
                        'card_type' => 'NAGAD-Nagad',
                        'gateway_metadata' => json_encode(['demo_fixture' => true, 'movie_id' => $movie['id']]),
                        'created_at' => $boughtAt->toDateTimeString(),
                        'updated_at' => $boughtAt->toDateTimeString(),
                    ]);
                    $ctx->track('verified_payments', $vpPpv, 'sslcommerz_ppv');
                }

                $ppvRecords[] = ['ppv_id' => $existingPpv, 'user_id' => $uid, 'movie' => $movie, 'bought_at' => $boughtAt];
            }
        }

        // 3. SSLCOMMERZ Settlement Batch & Lines (reconciled + mismatch)
        $period = $ctx->asOfDhaka->format('Y-m');
        $batchRef = "SSL-BATCH-{$ctx->datasetId}-{$period}";
        $existingBatchId = DB::table('finance_settlement_batches')->where('reference_no', $batchRef)->value('id');
        $batchId = $existingBatchId ?: $ctx->deterministicUuid("settlement:{$period}");

        $settledSlice = array_slice($verifiedPayments, 0, min(15, count($verifiedPayments)));
        $grossSum = array_sum(array_column($settledSlice, 'amount_minor'));
        $feeSum = (int) round($grossSum * 0.025);
        $netSum = max(0, $grossSum - $feeSum);

        if (! $existingBatchId) {
            DB::table('finance_settlement_batches')->insert([
                'id' => $batchId,
                'gateway' => 'sslcommerz',
                'period' => $period,
                'reference_no' => $batchRef,
                'currency' => 'BDT',
                'total_gross_minor' => $grossSum,
                'total_fee_minor' => $feeSum,
                'total_net_minor' => $netSum,
                'line_count' => count($settledSlice),
                'matched_count' => count($settledSlice),
                'mismatch_count' => 0,
                'status' => 'posted',
                'imported_by' => $financeMaker->getKey(),
                'posted_by' => $financeChecker->getKey(),
                'posted_at' => $now->copy()->subDay()->toDateTimeString(),
                'created_at' => $now->copy()->subDay()->toDateTimeString(),
                'updated_at' => $now->toDateTimeString(),
            ]);
            $ctx->track('finance_settlement_batches', $batchId, 'settlement');

            foreach ($settledSlice as $vp) {
                $fee = (int) round($vp['amount_minor'] * 0.025);
                $lineId = $ctx->deterministicUuid("settle-line:{$vp['id']}");
                DB::table('finance_settlement_lines')->insertOrIgnore([
                    'id' => $lineId,
                    'batch_id' => $batchId,
                    'tran_id' => $vp['ref'],
                    'bank_tran_id' => "BANK-{$vp['ref']}",
                    'verified_payment_id' => $vp['id'],
                    'allocated_payment_id' => $vp['id'],
                    'gross_minor' => $vp['amount_minor'],
                    'gateway_fee_minor' => $fee,
                    'net_minor' => $vp['amount_minor'] - $fee,
                    'currency' => 'BDT',
                    'settled_at' => $now->copy()->subDay()->toDateTimeString(),
                    'match_status' => 'matched',
                    'created_at' => $now->copy()->subDay()->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]);
            }
        }

        $ctx->entities['verified_payments'] = $verifiedPayments;
        $ctx->entities['refunds'] = $refunds;
        $ctx->entities['ppv_records'] = $ppvRecords;
        $ctx->entities['settlement_summary'] = ['gross' => $grossSum, 'fee' => $feeSum, 'net' => $netSum];
    }
}
