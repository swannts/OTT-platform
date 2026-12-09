<?php

namespace App\Contracts\Services;

use App\Models\MarketingCampaign;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Modules\Banner\Models\Banner;

interface AdminMarketingServiceInterface
{
    public function homepageConfig(): array;

    public function homepageCatalog(array $filters): LengthAwarePaginator;

    public function updateHomepageConfig(User $actor, array $data): array;

    public function saveHomepageDraft(User $actor, array $data): array;

    public function previewHomepage(?User $actor, string $previewToken, ?array $validatedPayload): array;

    public function scheduleHomepage(User $actor, string $scheduledAt, array $configData): array;

    public function homepageRevisions(): LengthAwarePaginator;

    public function rollbackHomepageRevision(User $actor, string $revision): array;

    public function publicHomepageConfig(): array;

    public function overview(): array;

    public function campaigns(?string $status, int $perPage): LengthAwarePaginator;

    public function createCampaign(User $actor, array $data): MarketingCampaign;

    public function updateCampaign(User $actor, MarketingCampaign $campaign, array $data): MarketingCampaign;

    public function submitForApproval(User $actor, MarketingCampaign $campaign): MarketingCampaign;

    public function approveCampaign(User $actor, MarketingCampaign $campaign): MarketingCampaign;

    public function rejectCampaign(User $actor, MarketingCampaign $campaign, string $reviewNote): MarketingCampaign;

    public function scheduleCampaign(User $actor, MarketingCampaign $campaign, array $data): MarketingCampaign;

    public function pauseCampaign(User $actor, MarketingCampaign $campaign): MarketingCampaign;

    public function analytics(MarketingCampaign $campaign): array;

    public function publicLanding(string $slug): array;

    public function publicFeaturedCollections(): Collection;

    public function segments(): array;

    public function banners(int $perPage): LengthAwarePaginator;

    public function bannerContentTypes(): array;

    public function uploadBannerArtwork(UploadedFile $image): array;

    public function saveBanner(User $actor, ?Banner $banner, array $data): array;

    public function deleteBanner(User $actor, Banner $banner): array;
}
