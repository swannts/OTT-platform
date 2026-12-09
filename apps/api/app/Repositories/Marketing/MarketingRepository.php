<?php

namespace App\Repositories\Marketing;

use App\Contracts\Repositories\MarketingRepositoryInterface;
use App\Models\MarketingCampaign;
use App\Models\MarketingConsent;
use App\Support\Marketing\CampaignAudience;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Banner\Models\Banner;
use Modules\Coupon\Models\Coupon;

class MarketingRepository implements MarketingRepositoryInterface
{
    public function findHomepageConfigRow(array $columns = ['*']): ?object
    {
        return DB::table('web_homepage_configs')->where('id', 1)->first($columns);
    }

    public function lockHomepageConfigRow(): ?object
    {
        return DB::table('web_homepage_configs')->where('id', 1)->lockForUpdate()->first();
    }

    public function insertHomepageRevision(array $attributes): void
    {
        DB::table('web_homepage_config_revisions')->insert($attributes);
    }

    public function updateOrInsertHomepageConfig(array $attributes): void
    {
        DB::table('web_homepage_configs')->updateOrInsert(['id' => 1], $attributes);
    }

    public function paginateHomepageRevisions(int $perPage = 20): LengthAwarePaginator
    {
        return DB::table('web_homepage_config_revisions as revisions')
            ->leftJoin('users', 'users.id', '=', 'revisions.created_by')
            ->orderByDesc('revisions.id')
            ->paginate($perPage, [
                'revisions.public_id',
                'revisions.change_type',
                'revisions.created_at',
                'users.first_name',
                'users.last_name',
            ]);
    }

    public function findHomepageRevisionByPublicId(string $publicId): ?object
    {
        return DB::table('web_homepage_config_revisions')->where('public_id', $publicId)->first();
    }

    public function paginateHomepageLiveTvCatalog(?string $search, int $page, int $perPage = 20): LengthAwarePaginator
    {
        $query = DB::table('live_tv_channel')->where('status', 1)->whereNull('deleted_at');

        if (! empty($search)) {
            $term = '%'.addcslashes($search, '%_\\').'%';
            $query->where(fn ($builder) => $builder->where('name', 'like', $term)->orWhere('name_bn', 'like', $term)->orWhere('slug', 'like', $term));
        }

        return $query->orderByDesc('updated_at')->orderByDesc('id')->paginate($perPage, ['*'], 'page', $page);
    }

    public function paginateHomepageEntertainmentCatalog(string $contentType, ?string $search, int $page, int $perPage = 20): LengthAwarePaginator
    {
        $query = DB::table('entertainments')
            ->where('type', $contentType)
            ->where('status', 1)
            ->whereNull('deleted_at')
            ->whereDate('release_date', '<=', today());

        if (! empty($search)) {
            $term = '%'.addcslashes($search, '%_\\').'%';
            $query->where(fn ($builder) => $builder->where('name', 'like', $term)->orWhere('name_bn', 'like', $term)->orWhere('slug', 'like', $term));
        }

        return $query->orderByDesc('release_date')->orderByDesc('id')->paginate($perPage, ['*'], 'page', $page);
    }

    public function countActiveLiveTvChannelsByIds(array $ids): int
    {
        return DB::table('live_tv_channel')
            ->whereIn('id', $ids)
            ->where('status', 1)
            ->whereNull('deleted_at')
            ->count();
    }

    public function countReleasedEntertainmentsByIds(string $contentType, array $ids): int
    {
        return DB::table('entertainments')
            ->whereIn('id', $ids)
            ->where('type', $contentType)
            ->where('status', 1)
            ->whereNull('deleted_at')
            ->whereDate('release_date', '<=', today())
            ->count();
    }

    public function findLegacyMobileSetting(string $slug): ?object
    {
        return DB::table('mobile_settings')
            ->where('slug', $slug)
            ->whereNull('deleted_at')
            ->first(['value', 'type']);
    }

    public function getMoviesByIds(array $ids): Collection
    {
        return DB::table('entertainments')
            ->select(['id', 'name', 'name_bn', 'slug', 'poster_url', 'thumbnail_url', 'poster_tv_url', 'release_date', 'imdb_rating', 'movie_access', 'type'])
            ->whereIn('id', $ids)
            ->where('type', 'movie')
            ->where('status', 1)
            ->whereNull('deleted_at')
            ->whereDate('release_date', '<=', today())
            ->get()
            ->keyBy(fn ($movie) => (string) $movie->id);
    }

    public function getLiveTvChannelsByIds(array $ids): Collection
    {
        return DB::table('live_tv_channel')
            ->select(['id', 'name', 'name_bn', 'poster_url', 'thumb_url'])
            ->whereIn('id', $ids)
            ->where('status', 1)
            ->whereNull('deleted_at')
            ->get()
            ->keyBy(fn ($item) => (string) $item->id);
    }

    public function getEntertainmentsByIds(string $contentType, array $ids): Collection
    {
        return DB::table('entertainments')
            ->select(['id', 'name', 'name_bn', 'poster_url', 'thumbnail_url', 'poster_tv_url'])
            ->whereIn('id', $ids)
            ->where('type', $contentType)
            ->where('status', 1)
            ->whereNull('deleted_at')
            ->whereDate('release_date', '<=', today())
            ->get()
            ->keyBy(fn ($item) => (string) $item->id);
    }

    public function countCampaigns(?string $status = null): int
    {
        $query = MarketingCampaign::query();
        if ($status !== null) {
            $query->where('status', $status);
        }

        return $query->count();
    }

    public function countBanners(): int
    {
        return Banner::query()->count();
    }

    public function countConsentsByChannel(string $channel): int
    {
        return MarketingConsent::query()
            ->where('channel', $channel)
            ->where('consented', true)
            ->count();
    }

    public function paginateCampaigns(?string $status, int $perPage): LengthAwarePaginator
    {
        return MarketingCampaign::query()
            ->withCount([
                'deliveries as recipients_count',
                'deliveries as sent_count' => fn ($q) => $q->where('status', 'sent'),
                'deliveries as failed_count' => fn ($q) => $q->where('status', 'failed'),
            ])
            ->when($status !== null && $status !== '', fn ($q) => $q->where('status', $status))
            ->latest()
            ->paginate($perPage);
    }

    public function createCampaign(array $attributes): MarketingCampaign
    {
        return MarketingCampaign::query()->create($attributes);
    }

    public function updateCampaign(MarketingCampaign $campaign, array $attributes): MarketingCampaign
    {
        $campaign->fill($attributes)->save();

        return $campaign->fresh();
    }

    public function saveCampaign(MarketingCampaign $campaign): MarketingCampaign
    {
        $campaign->save();

        return $campaign;
    }

    public function getCampaignAnalytics(MarketingCampaign $campaign): Collection
    {
        return $campaign->deliveries()
            ->select(
                'channel',
                'variant',
                'status',
                DB::raw('COUNT(*) as count'),
                DB::raw('SUM(opened_at IS NOT NULL) as opens'),
                DB::raw('SUM(clicked_at IS NOT NULL) as clicks')
            )
            ->groupBy('channel', 'variant', 'status')
            ->get();
    }

    public function findPublishedLandingCampaignOrFail(string $slug): MarketingCampaign
    {
        return MarketingCampaign::query()
            ->where('slug', $slug)
            ->whereIn('kind', ['landing_page', 'promotion'])
            ->where('status', 'published')
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->firstOrFail();
    }

    public function getPublishedFeaturedCollections(int $limit = 20): Collection
    {
        return MarketingCampaign::query()
            ->where('kind', 'featured_collection')
            ->where('status', 'published')
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->latest('published_at')
            ->limit($limit)
            ->get(['id', 'name', 'slug', 'featured_content', 'published_at', 'expires_at']);
    }

    public function findEligibleCoupon(int $couponId): ?Coupon
    {
        return Coupon::query()
            ->whereKey($couponId)
            ->where('status', true)
            ->where(fn ($query) => $query->whereNull('start_date')->orWhereDate('start_date', '<=', today()))
            ->where(fn ($query) => $query->whereNull('expire_date')->orWhereDate('expire_date', '>=', today()))
            ->first();
    }

    public function hasEligibleCoupon(int $couponId): bool
    {
        return Coupon::query()
            ->whereKey($couponId)
            ->where('status', true)
            ->where(fn ($query) => $query->whereNull('start_date')->orWhereDate('start_date', '<=', today()))
            ->where(fn ($query) => $query->whereNull('expire_date')->orWhereDate('expire_date', '>=', today()))
            ->exists();
    }

    public function countConsentedSegmentUsers(string $segment, string $channel, int $isSubscribe): int
    {
        return CampaignAudience::query($segment, $channel)
            ->where('users.is_subscribe', $isSubscribe)
            ->count();
    }

    public function paginateBanners(int $perPage): LengthAwarePaginator
    {
        return Banner::query()->latest()->paginate($perPage);
    }

    public function hasActiveContent(string $table, array $where = []): bool
    {
        $query = DB::table($table)->where('status', true)->whereNull('deleted_at');
        foreach ($where as $column => $expected) {
            $query->where($column, $expected);
        }

        return $query->exists();
    }

    public function saveBanner(Banner $banner): Banner
    {
        $banner->save();

        return $banner;
    }

    public function deleteBanner(Banner $banner): void
    {
        $banner->delete();
    }
}
