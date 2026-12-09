<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminMarketingServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Marketing\ApproveMarketingCampaignRequest;
use App\Http\Requests\API\Marketing\HomepageCatalogRequest;
use App\Http\Requests\API\Marketing\ListMarketingBannersRequest;
use App\Http\Requests\API\Marketing\ListMarketingCampaignsRequest;
use App\Http\Requests\API\Marketing\ManageHomepageBannersRequest;
use App\Http\Requests\API\Marketing\ManageMarketingCampaignRequest;
use App\Http\Requests\API\Marketing\PreviewHomepageRequest;
use App\Http\Requests\API\Marketing\RejectMarketingCampaignRequest;
use App\Http\Requests\API\Marketing\SaveHomepageDraftRequest;
use App\Http\Requests\API\Marketing\SaveMarketingBannerRequest;
use App\Http\Requests\API\Marketing\SaveMarketingCampaignRequest;
use App\Http\Requests\API\Marketing\ScheduleHomepageRequest;
use App\Http\Requests\API\Marketing\ScheduleMarketingCampaignRequest;
use App\Http\Requests\API\Marketing\UpdateHomepageConfigRequest;
use App\Http\Requests\API\Marketing\UploadBannerArtworkRequest;
use App\Models\MarketingCampaign;
use Illuminate\Http\JsonResponse;
use Modules\Banner\Models\Banner;

class AdminMarketingController extends Controller
{
    public function __construct(
        private readonly AdminMarketingServiceInterface $service,
    ) {
    }

    public function homepageConfig(): JsonResponse
    {
        return response()->json(['data' => $this->service->homepageConfig()]);
    }

    public function homepageCatalog(HomepageCatalogRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->service->homepageCatalog($request->validated())]);
    }

    public function updateHomepageConfig(UpdateHomepageConfigRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->service->updateHomepageConfig($request->user(), $request->validated())]);
    }

    public function saveHomepageDraft(SaveHomepageDraftRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->service->saveHomepageDraft($request->user(), $request->validated())]);
    }

    public function previewHomepage(PreviewHomepageRequest $request): JsonResponse
    {
        $token = trim((string) $request->query('preview_token', ''));

        return response()->json([
            'data' => $this->service->previewHomepage($request->user(), $token, $request->validated()),
        ]);
    }

    public function scheduleHomepage(ScheduleHomepageRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $scheduledAt = $validated['scheduled_at'];
        unset($validated['scheduled_at']);

        return response()->json([
            'data' => $this->service->scheduleHomepage($request->user(), $scheduledAt, $validated),
        ]);
    }

    public function homepageRevisions(ManageHomepageBannersRequest $request): JsonResponse
    {
        return response()->json($this->service->homepageRevisions());
    }

    public function rollbackHomepageRevision(ManageHomepageBannersRequest $request, string $revision): JsonResponse
    {
        return response()->json($this->service->rollbackHomepageRevision($request->user(), $revision));
    }

    public function publicHomepageConfig(): JsonResponse
    {
        return response()->json(['data' => $this->service->publicHomepageConfig()]);
    }

    public function overview(ManageMarketingCampaignRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->service->overview()]);
    }

    public function campaigns(ListMarketingCampaignsRequest $request): JsonResponse
    {
        $validated = $request->validated();

        return response()->json(
            $this->service->campaigns($validated['status'] ?? null, (int) ($validated['per_page'] ?? 25))
        );
    }

    public function createCampaign(SaveMarketingCampaignRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->service->createCampaign($request->user(), $request->validated()),
        ], 201);
    }

    public function updateCampaign(SaveMarketingCampaignRequest $request, MarketingCampaign $campaign): JsonResponse
    {
        return response()->json([
            'data' => $this->service->updateCampaign($request->user(), $campaign, $request->validated()),
        ]);
    }

    public function submitForApproval(ManageMarketingCampaignRequest $request, MarketingCampaign $campaign): JsonResponse
    {
        return response()->json([
            'data' => $this->service->submitForApproval($request->user(), $campaign),
        ]);
    }

    public function approveCampaign(ApproveMarketingCampaignRequest $request, MarketingCampaign $campaign): JsonResponse
    {
        return response()->json([
            'data' => $this->service->approveCampaign($request->user(), $campaign),
        ]);
    }

    public function rejectCampaign(RejectMarketingCampaignRequest $request, MarketingCampaign $campaign): JsonResponse
    {
        return response()->json([
            'data' => $this->service->rejectCampaign($request->user(), $campaign, $request->validated('review_note')),
        ]);
    }

    public function scheduleCampaign(ScheduleMarketingCampaignRequest $request, MarketingCampaign $campaign): JsonResponse
    {
        return response()->json([
            'data' => $this->service->scheduleCampaign($request->user(), $campaign, $request->validated()),
        ]);
    }

    public function pauseCampaign(ManageMarketingCampaignRequest $request, MarketingCampaign $campaign): JsonResponse
    {
        return response()->json([
            'data' => $this->service->pauseCampaign($request->user(), $campaign),
        ]);
    }

    public function analytics(ManageMarketingCampaignRequest $request, MarketingCampaign $campaign): JsonResponse
    {
        return response()->json([
            'data' => $this->service->analytics($campaign),
        ]);
    }

    public function publicLanding(string $slug): JsonResponse
    {
        return response()->json(['data' => $this->service->publicLanding($slug)]);
    }

    public function publicFeaturedCollections(): JsonResponse
    {
        return response()->json(['data' => $this->service->publicFeaturedCollections()]);
    }

    public function segments(ManageMarketingCampaignRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->service->segments()]);
    }

    public function banners(ListMarketingBannersRequest $request): JsonResponse
    {
        return response()->json($this->service->banners((int) ($request->validated('per_page') ?? 50)));
    }

    public function bannerContentTypes(ManageHomepageBannersRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->service->bannerContentTypes()]);
    }

    public function uploadBannerArtwork(UploadBannerArtworkRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->service->uploadBannerArtwork($request->file('image')),
        ], 201);
    }

    public function saveBanner(SaveMarketingBannerRequest $request, ?Banner $banner = null): JsonResponse
    {
        $result = $this->service->saveBanner($request->user(), $banner, $request->validated());

        return response()->json(['data' => $result['banner']], $result['created'] ? 201 : 200);
    }

    public function deleteBanner(ManageHomepageBannersRequest $request, Banner $banner): JsonResponse
    {
        return response()->json(['data' => $this->service->deleteBanner($request->user(), $banner)]);
    }
}
