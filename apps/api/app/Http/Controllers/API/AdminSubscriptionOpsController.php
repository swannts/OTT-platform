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

class AdminSubscriptionOpsController extends Controller
{
    public function adjustments(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'subscriptions.view'), 403);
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
        abort_unless(ExplicitPermission::allows($request->user(), 'subscriptions.plans.update'), 403);
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'subscription_id' => ['sometimes', 'nullable', 'integer', 'exists:subscriptions,id'],
            'plan_id' => ['sometimes', 'nullable', 'integer', 'exists:plan,id'],
            'adjustment_type' => ['required', 'in:complimentary,extension,grace_period,reconciliation'],
            'days' => ['required', 'integer', 'min:1', 'max:365'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'idempotency_key' => ['required', 'uuid'],
        ]);

        $existing = DB::table('subscription_adjustments')->where('idempotency_key', $data['idempotency_key'])->first();
        if ($existing) {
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
        abort_unless(ExplicitPermission::allows($request->user(), 'subscriptions.plans.update'), 403);
        $data = $request->validate([
            'decision' => ['required', 'in:approve,reject'],
            'note' => ['required', 'string', 'min:3', 'max:500'],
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

            // Apply governed complimentary grant / extension without fabricating financial records.
            if ($row->subscription_id) {
                $sub = Subscription::query()->whereKey($row->subscription_id)->lockForUpdate()->firstOrFail();
                $base = $sub->end_date && Carbon::parse($sub->end_date)->isFuture() ? Carbon::parse($sub->end_date) : $now;
                $sub->forceFill([
                    'status' => 'active',
                    'end_date' => $base->copy()->addDays((int) $row->days),
                ])->save();
            } elseif ($row->plan_id) {
                $plan = Plan::query()->findOrFail($row->plan_id);
                $latest = Subscription::query()->where('user_id', $row->user_id)->where('status', 'active')->latest('id')->first();
                $base = $latest && $latest->end_date && Carbon::parse($latest->end_date)->isFuture() ? Carbon::parse($latest->end_date) : $now;
                Subscription::query()->create([
                    'plan_id' => $plan->id,
                    'user_id' => $row->user_id,
                    'name' => $plan->name.' (Governed '.$row->adjustment_type.')',
                    'identifier' => $plan->identifier,
                    'type' => $plan->duration ?? 'month',
                    'duration' => (string) $row->days,
                    'level' => $plan->level ?? 1,
                    'amount' => 0,
                    'total_amount' => 0,
                    'status' => 'active',
                    'is_trial' => 0,
                    'start_date' => $now,
                    'end_date' => $base->copy()->addDays((int) $row->days),
                    'payment_id' => null,
                ]);
            }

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
            $now = now('UTC');
            $base = $ppv->view_expiry_date && Carbon::parse($ppv->view_expiry_date)->isFuture()
                ? Carbon::parse($ppv->view_expiry_date)
                : $now;
            $before = ['view_expiry_date' => $ppv->view_expiry_date];
            $ppv->forceFill(['view_expiry_date' => $base->copy()->addDays((int) $data['days'])])->save();
            $audit->record($request->user(), 'ppv.rental.extended', PayPerView::class, $ppv->id, $before, ['view_expiry_date' => $ppv->view_expiry_date, 'reason' => trim($data['reason'])]);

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
