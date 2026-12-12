<?php

namespace App\Repositories\Finance;

use App\Contracts\Repositories\FinanceRepositoryInterface;
use App\Models\PaymentDispute;
use App\Models\PaymentProviderEvent;
use App\Models\RefundRequest;
use App\Models\VerifiedPayment;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Frontend\Models\PayPerView;
use Modules\Subscriptions\Models\Subscription;

final class FinanceRepository implements FinanceRepositoryInterface
{
    public function getOverviewMetrics(): array
    {
        return [
            'verified_payments' => VerifiedPayment::query()->whereNotNull('fulfilled_at')->count(),
            'initiated_payments' => VerifiedPayment::query()->whereNull('fulfilled_at')->count(),
            'pending_refunds' => RefundRequest::query()->whereIn('status', ['pending', 'approved', 'processing'])->count(),
            'open_disputes' => PaymentDispute::query()->whereNotIn('status', ['won', 'lost', 'closed'])->count(),
            'recent_refunds' => RefundRequest::query()->where('status', 'succeeded')->where('executed_at', '>=', now()->subDays(30))->count(),
        ];
    }

    public function paymentFeedQuery(array $filters): Builder
    {
        $verified = DB::table('verified_payments as p')->leftJoin('users as u', 'u.id', '=', 'p.user_id')
            ->selectRaw("'verified' as source, CAST(p.id AS CHAR) as source_id, p.id as verified_payment_id, p.gateway, p.card_type as payment_method, p.provider_reference, p.user_id, p.purchase_type, p.purchase_id, p.amount_minor, NULL as amount_major, p.currency, CASE WHEN JSON_UNQUOTE(JSON_EXTRACT(p.gateway_metadata, '$.status')) IN ('risk_held', 'risk_rejected', 'refunded') THEN JSON_UNQUOTE(JSON_EXTRACT(p.gateway_metadata, '$.status')) WHEN p.fulfilled_at IS NULL THEN 'initiated' ELSE 'paid' END as status, p.fulfillment_type, p.fulfillment_id, p.gateway_metadata, TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) as user_name, u.email as user_email, p.created_at");

        $legacySubscriptions = DB::table('subscriptions_transactions as t')->join('subscriptions as s', 's.id', '=', 't.subscriptions_id')
            ->leftJoin('users as u', 'u.id', '=', 't.user_id')->whereNull('t.deleted_at')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('verified_payments as v')->whereColumn('v.gateway', 't.payment_type')->whereColumn('v.provider_reference', 't.transaction_id')->whereColumn('v.user_id', 't.user_id'))
            ->selectRaw("'legacy_subscription' as source, CAST(t.id AS CHAR) as source_id, NULL as verified_payment_id, t.payment_type as gateway, NULL as payment_method, t.transaction_id as provider_reference, t.user_id, 'subscription' as purchase_type, s.plan_id as purchase_id, NULL as amount_minor, t.amount as amount_major, t.currency_code as currency, COALESCE(t.payment_status, 'unknown') as status, 'subscription' as fulfillment_type, s.id as fulfillment_id, NULL as gateway_metadata, TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) as user_name, u.email as user_email, t.created_at");

        $legacyPpv = DB::table('payperviewstransactions as t')->join('pay_per_views as ppv', 'ppv.id', '=', 't.pay_per_view_id')
            ->leftJoin('users as u', 'u.id', '=', 't.user_id')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('verified_payments as v')->whereColumn('v.gateway', 't.payment_type')->whereColumn('v.provider_reference', 't.transaction_id')->whereColumn('v.user_id', 't.user_id'))
            ->selectRaw("'legacy_pay_per_view' as source, CAST(t.id AS CHAR) as source_id, NULL as verified_payment_id, t.payment_type as gateway, NULL as payment_method, t.transaction_id as provider_reference, t.user_id, 'pay_per_view' as purchase_type, ppv.id as purchase_id, NULL as amount_minor, t.amount as amount_major, NULL as currency, COALESCE(t.payment_status, 'unknown') as status, 'pay_per_view' as fulfillment_type, ppv.id as fulfillment_id, NULL as gateway_metadata, TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) as user_name, u.email as user_email, t.created_at");

        $query = DB::query()->fromSub($verified->unionAll($legacySubscriptions)->unionAll($legacyPpv), 'payments')->select('*');

        if (! empty($filters['gateway'])) {
            $query->where('gateway', strtolower((string) $filters['gateway']));
        }
        if (! empty($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        }
        if (! empty($filters['from'])) {
            $query->whereDate('created_at', '>=', Carbon::parse($filters['from'])->toDateString());
        }
        if (! empty($filters['to'])) {
            $query->whereDate('created_at', '<=', Carbon::parse($filters['to'])->toDateString());
        }
        if (! empty($filters['search'])) {
            $needle = '%'.trim((string) $filters['search']).'%';
            $query->where(fn (Builder $builder) => $builder->where('provider_reference', 'like', $needle)
                ->orWhere('user_email', 'like', $needle)
                ->orWhere('user_name', 'like', $needle)
                ->orWhere('user_id', 'like', $needle));
        }

        return $query;
    }

    public function paginatePayments(array $filters): LengthAwarePaginator
    {
        $perPage = min(max((int) ($filters['per_page'] ?? 25), 1), 100);

        return $this->paymentFeedQuery($filters)->orderByDesc('created_at')->paginate($perPage);
    }

    public function getPaymentRefunds(int $paymentId): EloquentCollection
    {
        return RefundRequest::query()
            ->where('verified_payment_id', $paymentId)
            ->with(['requester:id,first_name,last_name,email', 'reviewer:id,first_name,last_name,email'])
            ->latest()
            ->get();
    }

    public function getPaymentDisputes(int $paymentId): EloquentCollection
    {
        return PaymentDispute::query()->where('verified_payment_id', $paymentId)->latest()->get();
    }

    public function findSubscriptionInvoiceData(int $subscriptionId): mixed
    {
        return Subscription::query()->with(['plan', 'subscription_transaction', 'user'])->findOrFail($subscriptionId);
    }

    public function findPpvReceiptData(int $ppvId): mixed
    {
        return PayPerView::query()->with(['movie', 'episode', 'video', 'user', 'PayperviewTransaction'])->findOrFail($ppvId);
    }

    public function getBatchReconcileCandidates(int $limit): EloquentCollection
    {
        return VerifiedPayment::query()
            ->where(function ($query): void {
                $query->whereNull('fulfilled_at')
                    ->orWhereNotExists(function ($runs): void {
                        $runs->selectRaw('1')
                            ->from('payment_reconciliation_runs as r')
                            ->whereColumn('r.verified_payment_id', 'verified_payments.id')
                            ->where('r.result', 'matched');
                    });
            })
            ->latest('id')
            ->limit($limit)
            ->get();
    }

    public function paginateDisputes(int $perPage): LengthAwarePaginator
    {
        return PaymentDispute::query()->with('payment.user:id,first_name,last_name,email')->latest('updated_at')->paginate($perPage);
    }

    public function listFailedProviderEvents(int $limit = 50): EloquentCollection
    {
        return PaymentProviderEvent::query()
            ->whereIn('status', ['failed', 'received'])
            ->latest('updated_at')
            ->limit($limit)
            ->get([
                'id', 'gateway', 'event_id', 'event_type', 'provider_reference',
                'status', 'attempts', 'failure_code', 'updated_at',
            ]);
    }

    public function getReconciliationSummary(): array
    {
        $verifiedMissing = VerifiedPayment::query()->whereNotNull('fulfilled_at')->where(function ($query): void {
            $query->where(function ($subscription): void {
                $subscription->where('purchase_type', 'subscription')->whereNotExists(function ($ledger): void {
                    $ledger->selectRaw('1')->from('subscriptions_transactions as t')
                        ->whereColumn('t.user_id', 'verified_payments.user_id')->whereColumn('t.transaction_id', 'verified_payments.provider_reference')
                        ->whereColumn('t.payment_type', 'verified_payments.gateway');
                });
            })->orWhere(function ($ppv): void {
                $ppv->where('purchase_type', 'pay_per_view')->whereNotExists(function ($ledger): void {
                    $ledger->selectRaw('1')->from('payperviewstransactions as t')
                        ->whereColumn('t.user_id', 'verified_payments.user_id')->whereColumn('t.transaction_id', 'verified_payments.provider_reference')
                        ->whereColumn('t.payment_type', 'verified_payments.gateway');
                });
            });
        });

        $refundBalances = RefundRequest::query()->select('verified_payment_id', DB::raw('SUM(amount_minor) as refund_total'))
            ->whereIn('status', ['processing', 'succeeded'])->groupBy('verified_payment_id')->get();

        return [
            'verified_fulfillments_missing_ledger' => $verifiedMissing->count(),
            'refund_amounts_by_currency' => RefundRequest::query()->select('currency', DB::raw('SUM(amount_minor) as amount_minor'), DB::raw('COUNT(*) as refunds'))
                ->whereIn('status', ['processing', 'succeeded'])->groupBy('currency')->get(),
            'open_disputes' => PaymentDispute::query()->whereNotIn('status', ['won', 'lost', 'closed'])->count(),
            'refund_balance_rows' => $refundBalances->count(),
        ];
    }

    public function listReconciliationHistory(int $limit = 50): Collection
    {
        return DB::table('payment_reconciliation_runs as r')
            ->join('verified_payments as p', 'p.id', '=', 'r.verified_payment_id')
            ->leftJoin('users as u', 'u.id', '=', 'r.performed_by')
            ->latest('r.id')
            ->limit($limit)
            ->get([
                'r.id', 'r.verified_payment_id', 'p.gateway', 'p.provider_reference',
                'r.provider_status', 'r.provider_amount_minor', 'r.provider_currency',
                'r.provider_refunded_minor', 'r.local_refunded_minor', 'r.refunds_match',
                'r.amount_matches', 'r.currency_matches', 'r.status_matches', 'r.result',
                'r.failure_code', 'r.created_at', 'u.first_name as performer_first_name',
                'u.last_name as performer_last_name', 'u.email as performer_email',
            ]);
    }

    public function getReportData(?string $from, ?string $to): array
    {
        $fromDate = $from ? Carbon::parse($from)->toDateString() : null;
        $toDate = $to ? Carbon::parse($to)->toDateString() : null;

        $payments = VerifiedPayment::query()->whereNotNull('fulfilled_at')
            ->when($fromDate, fn ($query) => $query->whereDate('fulfilled_at', '>=', $fromDate))
            ->when($toDate, fn ($query) => $query->whereDate('fulfilled_at', '<=', $toDate))
            ->selectRaw('DATE(fulfilled_at) as settlement_day, gateway, currency, COUNT(*) as paid_count, SUM(amount_minor) as gross_minor')
            ->groupBy('settlement_day', 'gateway', 'currency')
            ->orderByDesc('settlement_day')
            ->get();

        $refunds = RefundRequest::query()->whereIn('status', ['processing', 'succeeded'])
            ->when($fromDate, fn ($query) => $query->whereDate('executed_at', '>=', $fromDate))
            ->when($toDate, fn ($query) => $query->whereDate('executed_at', '<=', $toDate))
            ->selectRaw('DATE(executed_at) as settlement_day, currency, COUNT(*) as refund_count, SUM(amount_minor) as refund_minor')
            ->groupBy('settlement_day', 'currency')
            ->orderByDesc('settlement_day')
            ->get();

        return ['payments' => $payments, 'refunds' => $refunds];
    }
}
