<?php

namespace App\Repositories\Ppv;

use App\Contracts\Repositories\PayPerViewOperationsRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class PayPerViewOperationsRepository implements PayPerViewOperationsRepositoryInterface
{
    public function paginateOffers(array $filters): LengthAwarePaginator
    {
        $sources = [];
        $sources[] = DB::table('entertainments')
            ->where('movie_access', 'pay-per-view')
            ->whereNull('deleted_at')
            ->selectRaw("'movie' as content_type, CASE WHEN type = 'tvshow' THEN type ELSE 'movie' END as entitlement_type, id, name as title, ".(Schema::hasColumn('entertainments', 'name_bn') ? 'name_bn' : 'NULL').' as title_bn, NULL as series_title, price, purchase_type, access_duration, available_for, discount, status, updated_at');

        $sources[] = DB::table('episodes')
            ->where('episodes.access', 'pay-per-view')
            ->whereNull('episodes.deleted_at')
            ->selectRaw("'episode' as content_type, 'episode' as entitlement_type, episodes.id, episodes.name as title, ".(Schema::hasColumn('episodes', 'name_bn') ? 'episodes.name_bn' : 'NULL').' as title_bn, parent.name as series_title, episodes.price, episodes.purchase_type, episodes.access_duration, episodes.available_for, episodes.discount, episodes.status, episodes.updated_at')
            ->leftJoin('entertainments as parent', 'parent.id', '=', 'episodes.entertainment_id');

        $sources[] = DB::table('videos')
            ->where('access', 'pay-per-view')
            ->whereNull('deleted_at')
            ->selectRaw("'video' as content_type, 'video' as entitlement_type, id, name as title, ".(Schema::hasColumn('videos', 'name_bn') ? 'name_bn' : 'NULL').' as title_bn, NULL as series_title, price, purchase_type, access_duration, available_for, discount, status, updated_at');

        $catalog = array_shift($sources);
        foreach ($sources as $source) {
            $catalog->unionAll($source);
        }

        $query = DB::query()->fromSub($catalog, 'offers');
        if (! empty($filters['content_type'])) {
            $query->where('content_type', $filters['content_type']);
        }
        if (isset($filters['status'])) {
            $query->where('status', $filters['status'] === 'active');
        }
        if (! empty($filters['search'])) {
            $needle = '%'.addcslashes(trim((string) $filters['search']), '%_\\').'%';
            $query->where(fn ($builder) => $builder->where('title', 'like', $needle)
                ->orWhere('title_bn', 'like', $needle)
                ->orWhere('series_title', 'like', $needle));
        }

        return $query->orderBy('title')->paginate(min(max((int) ($filters['per_page'] ?? 25), 1), 100));
    }

    public function getAccessCountsForType(string $entitlementType, array $ids): Collection
    {
        $typeCandidates = $entitlementType === 'tvshow' ? ['tvshow', 'tv_show'] : [$entitlementType];
        $now = now('UTC');

        return DB::table('pay_per_views')
            ->whereIn('type', $typeCandidates)
            ->whereIn('movie_id', $ids)
            ->selectRaw("movie_id, COUNT(*) as total_access, SUM(CASE WHEN (first_play_date IS NULL AND (view_expiry_date IS NULL OR view_expiry_date > ?)) OR (first_play_date IS NOT NULL AND ((COALESCE(access_duration, 0) > 0 AND DATE_ADD(first_play_date, INTERVAL access_duration DAY) > ?) OR (COALESCE(access_duration, 0) <= 0 AND (view_expiry_date IS NULL OR view_expiry_date > ?)))) THEN 1 ELSE 0 END) as active_access", [$now, $now, $now])
            ->whereNotExists(function ($revoked): void {
                $revoked->selectRaw('1')->from('payperviewstransactions as ppv_tx')
                    ->join('verified_payments as payment', function ($join): void {
                        $join->on('payment.gateway', '=', 'ppv_tx.payment_type')
                            ->on('payment.provider_reference', '=', 'ppv_tx.transaction_id')
                            ->on('payment.user_id', '=', 'ppv_tx.user_id')
                            ->on('payment.fulfillment_id', '=', 'ppv_tx.pay_per_view_id');
                    })
                    ->whereColumn('ppv_tx.pay_per_view_id', 'pay_per_views.id')
                    ->where('payment.purchase_type', 'pay_per_view')
                    ->where('payment.fulfillment_type', 'pay_per_view')
                    ->where(function ($status): void {
                        $status->where('payment.gateway_metadata->status', 'refunded')
                            ->orWhereNotNull('payment.gateway_metadata->entitlement_revoked_at');
                    });
            })
            ->groupBy('movie_id')
            ->get()
            ->keyBy('movie_id');
    }
}
