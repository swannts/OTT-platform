<?php

namespace App\Contracts\Repositories;

use App\Models\MarketingCampaign;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Modules\Banner\Models\Banner;
use Modules\Coupon\Models\Coupon;

interface MarketingRepositoryInterface
{
    public function findHomepageConfigRow(array $columns = ['*']): ?object;

    public function lockHomepageConfigRow(): ?object;

    public function insertHomepageRevision(array $attributes): void;

    public function updateOrInsertHomepageConfig(array $attributes): void;

    public function paginateHomepageRevisions(int $perPage = 20): LengthAwarePaginator;

    public function findHomepageRevisionByPublicId(string $publicId): ?object;

    public function paginateHomepageLiveTvCatalog(?string $search, int $page, int $perPage = 20): LengthAwarePaginator;

    public function paginateHomepageEntertainmentCatalog(string $contentType, ?string $search, int $page, int $perPage = 20): LengthAwarePaginator;

    public function countActiveLiveTvChannelsByIds(array $ids): int;

    public function countReleasedEntertainmentsByIds(string $contentType, array $ids): int;

    public function findLegacyMobileSetting(string $slug): ?object;

    public function getMoviesByIds(array $ids): Collection;

    public function getLiveTvChannelsByIds(array $ids): Collection;

    public function getEntertainmentsByIds(string $contentType, array $ids): Collection;

    public function countCampaigns(?string $status = null): int;

    public function countBanners(): int;

    public function countConsentsByChannel(string $channel): int;

    public function paginateCampaigns(?string $status, int $perPage): LengthAwarePaginator;

    public function createCampaign(array $attributes): MarketingCampaign;

    public function updateCampaign(MarketingCampaign $campaign, array $attributes): MarketingCampaign;

    public function saveCampaign(MarketingCampaign $campaign): MarketingCampaign;

    public function getCampaignAnalytics(MarketingCampaign $campaign): Collection;

    public function findPublishedLandingCampaignOrFail(string $slug): MarketingCampaign;

    public function getPublishedFeaturedCollections(int $limit = 20): Collection;

    public function findEligibleCoupon(int $couponId): ?Coupon;

    public function hasEligibleCoupon(int $couponId): bool;

    public function countConsentedSegmentUsers(string $segment, string $channel, int $isSubscribe): int;

    public function paginateBanners(int $perPage): LengthAwarePaginator;

    public function hasActiveContent(string $table, array $where = []): bool;

    public function saveBanner(Banner $banner): Banner;

    public function deleteBanner(Banner $banner): void;
}
