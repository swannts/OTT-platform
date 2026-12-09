<?php

namespace App\Services\Content;

use App\Models\AdminContentReviewSubmission;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class AdminCatalogSupport
{
    public function validateAccessRequirements(
        string $access,
        mixed $planId,
        mixed $price,
        mixed $purchaseType,
        mixed $availableFor,
        mixed $accessDuration,
    ): void {
        if ($access === 'paid') {
            abort_unless(! empty($planId), 422, 'Choose an active subscription plan for paid access.');
        }
        if ($access === 'pay-per-view') {
            abort_unless(
                is_numeric($price)
                    && in_array($purchaseType, ['rental', 'onetime'], true)
                    && (int) $availableFor > 0
                    && ($purchaseType !== 'rental' || (int) $accessDuration > 0),
                422,
                'Pay-per-view content needs a price, purchase type, availability window, and rental duration when applicable.',
            );
        }
    }

    /** @param array<string, mixed> $data */
    public function authorizeMediaAssetAssignment(Request $request, array $data): void
    {
        if (array_key_exists('media_asset_id', $data)) {
            abort_unless(
                ExplicitPermission::allows($request->user(), Permissions::MEDIA_UPDATE),
                403,
                'Media update permission is required to attach a source asset to catalog content.',
            );
        }
    }

    public function assertReadyMediaAsset(mixed $assetId): void
    {
        if ($assetId === null) {
            return;
        }
        $asset = DB::table('media_assets')->where('id', $assetId)->where('status', 'ready')
            ->whereIn('category', ['movie', 'episode', 'video', 'standalone_video'])->whereNull('deleted_at')->lockForUpdate()->first();
        abort_unless($asset, 422, 'Choose a ready media asset that supports this catalog content.');
    }

    public function abortIfReviewLocked(string $contentType, string $contentId): void
    {
        $reviewStatus = AdminContentReviewSubmission::query()
            ->where('content_type', $contentType)
            ->where('content_id', $contentId)
            ->latest('revision')
            ->value('status');

        abort_if(
            in_array($reviewStatus, ['in_review', 'approved'], true),
            409,
            'This content is locked while it is awaiting review or publication.',
        );
    }

    /** @return Collection<string, AdminContentReviewSubmission> */
    public function latestReviewStatuses(string $contentType, Collection $contentIds): Collection
    {
        if ($contentIds->isEmpty()) {
            return collect();
        }

        return AdminContentReviewSubmission::query()
            ->where('content_type', $contentType)
            ->whereIn('content_id', $contentIds)
            ->orderByDesc('revision')
            ->get(['content_id', 'status', 'revision'])
            ->unique('content_id')
            ->keyBy('content_id');
    }

    public function likeTerm(string $search): string
    {
        return '%'.addcslashes($search, '%_\\').'%';
    }

    /** @return array<string, int> */
    public function paginationMeta(LengthAwarePaginator $paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ];
    }
}
