<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Frontend\Models\PayPerView;
use Modules\Subscriptions\Models\Plan;
use Modules\Subscriptions\Models\Subscription;
use Modules\Subscriptions\Transformers\PlanlimitationMappingResource;

class AdminSubscriptionOpsController extends Controller
{
    public function adjustments(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'subscriptions.adjustments.view'), 403);
        $query = DB::table('subscription_adjustments as sa')
            ->leftJoin('users as u', 'u.id', '=', 'sa.user_id')
            ->select('sa.*', 'u.email as user_email');
        if ($request->filled('status')) {
            $query->where('sa.status', $request->string('status'));
        }

        return response()->json($query->orderByDesc('sa.created_at')->paginate(25));
    }

    public function requestAdjustment(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'subscriptions.adjustments.manage'), 403);
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'subscription_id' => ['sometimes', 'nullable', 'integer', 'exists:subscriptions,id'],
            'plan_id' => ['sometimes', 'nullable', 'integer', 'exists:plan,id'],
            'adjustment_type' => ['required', 'in:complimentary,extension,grace_period,reconciliation'],
            'days' => ['required', 'integer', 'min:1', 'max:365'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'idempotency_key' => ['required', 'uuid'],
        ]);

        if (empty($data['subscription_id']) && empty($data['plan_id'])) {
            abort(422, 'Either subscription_id or plan_id is required.');
        }

        if (! empty($data['subscription_id'])) {
            $ownedActive = Subscription::query()
                ->whereKey((int) $data['subscription_id'])
                ->where('user_id', (int) $data['user_id'])
                ->where('status', 'active')
                ->exists();
            abort_unless($ownedActive, 422, 'Target subscription must belong to the customer and be currently active.');
        }

        $existing = DB::table('subscription_adjustments')->where('idempotency_key', $data['idempotency_key'])->first();
        if ($existing) {
            $sameRequest = (int) $existing->submitted_by === (int) $request->user()->getKey()
                && (int) $existing->user_id === (int) $data['user_id']
                && (int) ($existing->subscription_id ?? 0) === (int) ($data['subscription_id'] ?? 0)
                && (int) ($existing->plan_id ?? 0) === (int) ($data['plan_id'] ?? 0)
                && $existing->adjustment_type === $data['adjustment_type']
                && (int) $existing->days === (int) $data['days']
                && $existing->reason === trim($data['reason']);
            abort_unless($sameRequest, 409, 'This idempotency key is already assigned to a different adjustment request.');

            return response()->json(['data' => $existing]);
        }

        $id = (string) Str::uuid7();
        $now = now('UTC');
        DB::table('subscription_adjustments')->insert([
            'id' => $id,
            'user_id' => (int) $data['user_id'],
            'subscription_id' => $data['subscription_id'] ?? null,
            'plan_id' => $data['plan_id'] ?? null,
            'adjustment_type' => $data['adjustment_type'],
            'days' => (int) $data['days'],
            'reason' => trim($data['reason']),
            'status' => 'pending_approval',
            'submitted_by' => $request->user()->getKey(),
            'idempotency_key' => $data['idempotency_key'],
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $audit->record($request->user(), 'subscriptions.adjustment.requested', 'subscription_adjustment', $id, null, $data);

        return response()->json(['data' => DB::table('subscription_adjustments')->where('id', $id)->first()], 201);
    }

    public function reviewAdjustment(Request $request, string $adjustment, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'subscriptions.adjustments.approve'), 403);
        $data = $request->validate([
            'decision' => ['required', 'in:approve,reject'],
            'note' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $updated = DB::transaction(function () use ($adjustment, $data, $request, $audit): object {
            $row = DB::table('subscription_adjustments')->where('id', $adjustment)->lockForUpdate()->first();
            abort_unless((bool) $row, 404);
            abort_if((int) $row->submitted_by === (int) $request->user()->getKey(), 403, 'Independent approver required.');
            abort_unless($row->status === 'pending_approval', 409, 'Adjustment is not awaiting approval.');

            $now = now('UTC');
            if ($data['decision'] === 'reject') {
                DB::table('subscription_adjustments')->where('id', $adjustment)->update([
                    'status' => 'rejected',
                    'reviewed_by' => $request->user()->getKey(),
                    'reviewed_at' => $now,
                    'review_note' => trim($data['note']),
                    'updated_at' => $now,
                ]);
                $audit->record($request->user(), 'subscriptions.adjustment.rejected', 'subscription_adjustment', $adjustment, ['status' => 'pending_approval'], ['status' => 'rejected']);

                return DB::table('subscription_adjustments')->where('id', $adjustment)->first();
            }

            // Serialize adjustments with payments/renewals/refunds via customer row lock.
            \App\Models\User::query()->whereKey($row->user_id)->lockForUpdate()->firstOrFail();

            // Record governed complimentary/extension access separately without mutating paid subscription rows.
            $plan = $row->plan_id ? Plan::query()->findOrFail($row->plan_id) : null;
            if (! $plan && $row->subscription_id) {
                $sourceSub = Subscription::query()
                    ->whereKey($row->subscription_id)
                    ->where('user_id', $row->user_id)
                    ->lockForUpdate()
                    ->firstOrFail();
                $plan = Plan::query()->findOrFail($sourceSub->plan_id);
            }
            abort_unless((bool) $plan, 422, 'A valid plan or source subscription is required.');

            $latestActive = Subscription::query()
                ->where('user_id', $row->user_id)
                ->whereIn('status', ['active', 'scheduled'])
                ->where('end_date', '>', $now)
                ->lockForUpdate()
                ->orderByDesc('end_date')
                ->first();

            $effectiveStart = $latestActive && $latestActive->end_date
                ? Carbon::parse($latestActive->end_date, 'UTC')
                : $now;
            $effectiveEnd = $effectiveStart->copy()->addDays((int) $row->days);
            $isImmediatelyActive = $effectiveStart->lte($now);
            $planLimitations = PlanlimitationMappingResource::collection($plan->planLimitation);

            $governedSub = Subscription::query()->create([
                'plan_id' => $plan->id,
                'user_id' => $row->user_id,
                'name' => $plan->name.' (Governed '.$row->adjustment_type.')',
                'identifier' => 'governed:'.$row->adjustment_type.':'.$row->id,
                'type' => 'day',
                'duration' => (string) $row->days,
                'level' => $plan->level ?? 1,
                'plan_type' => json_encode($planLimitations),
                'amount' => 0,
                'total_amount' => 0,
                'status' => $isImmediatelyActive ? 'active' : 'scheduled',
                'is_trial' => 0,
                'start_date' => $effectiveStart,
                'end_date' => $effectiveEnd,
                'payment_id' => null,
            ]);

            if (\Illuminate\Support\Facades\Schema::hasTable('governed_entitlement_periods')) {
                DB::table('governed_entitlement_periods')->insert([
                    'id' => (string) Str::uuid7(),
                    'adjustment_id' => $row->id,
                    'user_id' => $row->user_id,
                    'subscription_id' => $governedSub->id,
                    'grant_type' => $row->adjustment_type,
                    'duration_seconds' => (int) $row->days * 86400,
                    'period_start_at' => $effectiveStart,
                    'period_end_at' => $effectiveEnd,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            if ($isImmediatelyActive) {
                \App\Models\User::query()->whereKey($row->user_id)->update(['is_subscribe' => 1]);
            }

            DB::afterCommit(static fn () => \App\Services\Cache\SubscriptionEntitlementCache::invalidateFor((int) $row->user_id));

            DB::table('subscription_adjustments')->where('id', $adjustment)->update([
                'status' => 'applied',
                'reviewed_by' => $request->user()->getKey(),
                'reviewed_at' => $now,
                'applied_at' => $now,
                'review_note' => trim($data['note']),
                'updated_at' => $now,
            ]);
            $audit->record($request->user(), 'subscriptions.adjustment.applied', 'subscription_adjustment', $adjustment, ['status' => 'pending_approval'], ['status' => 'applied', 'days' => (int) $row->days]);

            return DB::table('subscription_adjustments')->where('id', $adjustment)->first();
        }, 3);

        return response()->json(['data' => $updated]);
    }

    public function extendPpvRental(Request $request, int $ppvId, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'ppv.operations.view') && ExplicitPermission::allows($request->user(), 'subscriptions.plans.update'), 403);
        $data = $request->validate([
            'days' => ['required', 'integer', 'min:1', 'max:90'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $updated = DB::transaction(function () use ($ppvId, $data, $request, $audit): PayPerView {
            $ppv = PayPerView::query()->lockForUpdate()->findOrFail($ppvId);
            $isRevoked = DB::table('payperviewstransactions as pt')
                ->join('verified_payments as vp', function ($join): void {
                    $join->on('vp.gateway', '=', 'pt.payment_type')
                        ->on('vp.provider_reference', '=', 'pt.transaction_id')
                        ->on('vp.user_id', '=', 'pt.user_id');
                })
                ->where('pt.pay_per_view_id', $ppv->id)
                ->where('vp.purchase_type', 'pay_per_view')
                ->where(function ($q): void {
                    $q->where('vp.gateway_metadata->status', 'refunded')
                        ->orWhereNotNull('vp.gateway_metadata->entitlement_revoked_at');
                })
                ->exists();
            abort_if($isRevoked, 409, 'Refunded or revoked PPV rentals cannot be extended.');

            $now = now('UTC');
            $before = ['view_expiry_date' => $ppv->view_expiry_date, 'access_duration' => $ppv->access_duration];
            if ($ppv->first_play_date !== null && (int) ($ppv->access_duration ?? 0) > 0) {
                $firstPlay = Carbon::parse($ppv->first_play_date);
                $currentEnd = $firstPlay->copy()->addDays((int) $ppv->access_duration);
                $newDuration = $currentEnd->isFuture()
                    ? (int) $ppv->access_duration + (int) $data['days']
                    : (int) ceil($firstPlay->floatDiffInDays($now)) + (int) $data['days'];
                $ppv->forceFill(['access_duration' => $newDuration])->save();
            } else {
                $base = $ppv->view_expiry_date && Carbon::parse($ppv->view_expiry_date)->isFuture()
                    ? Carbon::parse($ppv->view_expiry_date)
                    : $now;
                $ppv->forceFill(['view_expiry_date' => $base->copy()->addDays((int) $data['days'])])->save();
            }
            $audit->record($request->user(), 'ppv.rental.extended', PayPerView::class, $ppv->id, $before, [
                'view_expiry_date' => $ppv->view_expiry_date,
                'access_duration' => $ppv->access_duration,
                'reason' => trim($data['reason']),
            ]);

            return $ppv->fresh();
        }, 3);

        return response()->json(['data' => $updated]);
    }

    public function ppvRevenueReport(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'ppv.operations.view') && ExplicitPermission::allows($request->user(), 'finance.payments.view'), 403);

        $rows = DB::table('verified_payments as vp')
            ->where('vp.purchase_type', 'pay_per_view')
            ->whereNotNull('vp.fulfilled_at')
            ->groupBy('vp.purchase_id', 'vp.currency')
            ->selectRaw('vp.purchase_id, vp.currency, COUNT(*) as verified_purchases, SUM(vp.amount_minor) as gross_collected_minor')
            ->orderByDesc('gross_collected_minor')
            ->paginate(25);

        return response()->json($rows);
    }

    public function submitSupportSurvey(Request $request, int $ticket): JsonResponse
    {
        $user = $request->user();
        $row = DB::table('support_tickets')->where('id', $ticket)->where('customer_id', $user->getKey())->first();
        abort_unless((bool) $row, 404);
        $data = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'feedback' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        $now = now('UTC');
        DB::table('support_ticket_surveys')->updateOrInsert(
            ['ticket_id' => $ticket],
            [
                'id' => (string) Str::uuid7(),
                'rating' => (int) $data['rating'],
                'feedback' => $data['feedback'] ?? null,
                'submitted_at' => $now,
                'updated_at' => $now,
                'created_at' => $now,
            ]
        );

        return response()->json(['message' => 'Survey recorded.']);
    }
}
