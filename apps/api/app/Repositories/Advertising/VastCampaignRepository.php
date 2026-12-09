<?php

namespace App\Repositories\Advertising;

use App\Contracts\Repositories\VastCampaignRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class VastCampaignRepository implements VastCampaignRepositoryInterface
{
    public function paginateCampaigns(array $filters): LengthAwarePaginator
    {
        $query = DB::table('vast_ads_setting')->select([
            'public_id', 'name', 'type', 'url', 'duration', 'target_type', 'target_selection',
            'enable_skip', 'skip_after', 'frequency', 'status', 'start_date', 'end_date', 'updated_at',
        ])->orderByDesc('updated_at');

        if (($filters['status'] ?? null) === 'deleted') {
            $query->whereNotNull('deleted_at');
        } else {
            $query->whereNull('deleted_at');
            if (isset($filters['status'])) {
                $query->where('status', $filters['status'] === 'active');
            }
        }
        if (! empty($filters['search'])) {
            $query->where('name', 'like', '%'.trim((string) $filters['search']).'%');
        }

        return $query->paginate((int) ($filters['per_page'] ?? 25));
    }

    public function paginateRevisions(array $filters): LengthAwarePaginator
    {
        $query = DB::table('admin_vast_campaign_revisions as revisions')
            ->leftJoin('vast_ads_setting as campaigns', 'campaigns.id', '=', 'revisions.campaign_id')
            ->leftJoin('users as submitters', 'submitters.id', '=', 'revisions.submitted_by')
            ->leftJoin('users as reviewers', 'reviewers.id', '=', 'revisions.reviewed_by')
            ->select([
                'revisions.id', 'campaigns.public_id as campaign_public_id', 'revisions.operation',
                'revisions.snapshot', 'revisions.status', 'revisions.change_reason', 'revisions.review_note',
                'revisions.submitted_at', 'revisions.reviewed_at', 'revisions.created_at', 'revisions.updated_at',
                'submitters.first_name as submitter_first_name', 'submitters.last_name as submitter_last_name',
                'reviewers.first_name as reviewer_first_name', 'reviewers.last_name as reviewer_last_name',
            ])->orderByDesc('revisions.updated_at');

        if (isset($filters['status'])) {
            $query->where('revisions.status', $filters['status']);
        }

        return $query->paginate((int) ($filters['per_page'] ?? 25));
    }

    public function paginateTargets(string $type, ?string $search, int $perPage): LengthAwarePaginator
    {
        $query = DB::table(self::TARGET_TABLES[$type])
            ->whereNotNull('public_id')
            ->where('status', true)
            ->whereNull('deleted_at');

        if ($type === 'movie') {
            $query->where('type', 'movie');
        }
        $query->where('video_upload_type', '<>', 'Vimeo')->where('trailer_url_type', '<>', 'Vimeo');
        if ($search !== null && trim($search) !== '') {
            $query->where('name', 'like', '%'.trim($search).'%');
        }

        return $query->orderBy('name')->paginate($perPage, ['public_id', 'name']);
    }

    public function findActiveCampaignByPublicId(string $publicId, bool $lock = false): ?object
    {
        $query = DB::table('vast_ads_setting')->where('public_id', $publicId)->whereNull('deleted_at');
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    public function findActiveCampaignByIdForUpdate(int $id): ?object
    {
        return DB::table('vast_ads_setting')->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first();
    }

    public function insertCampaign(array $attributes): int
    {
        return DB::table('vast_ads_setting')->insertGetId($attributes);
    }

    public function updateCampaign(int $id, array $attributes): void
    {
        DB::table('vast_ads_setting')->where('id', $id)->update($attributes);
    }

    public function findRevisionById(string $id, bool $lock = false): ?object
    {
        $query = DB::table('admin_vast_campaign_revisions')->where('id', $id);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    public function findRevisionWithCampaign(string $id): ?object
    {
        return DB::table('admin_vast_campaign_revisions as revisions')
            ->leftJoin('vast_ads_setting as campaigns', 'campaigns.id', '=', 'revisions.campaign_id')
            ->where('revisions.id', $id)
            ->first([
                'revisions.id', 'campaigns.public_id as campaign_public_id', 'revisions.operation',
                'revisions.snapshot', 'revisions.status', 'revisions.change_reason', 'revisions.review_note',
                'revisions.submitted_at', 'revisions.reviewed_at', 'revisions.created_at', 'revisions.updated_at',
            ]);
    }

    public function insertRevision(array $attributes): void
    {
        DB::table('admin_vast_campaign_revisions')->insert($attributes);
    }

    public function updateRevision(string $id, array $attributes): void
    {
        DB::table('admin_vast_campaign_revisions')->where('id', $id)->update($attributes);
    }

    public function countActiveTargets(string $type, array $publicIds): int
    {
        $targets = DB::table(self::TARGET_TABLES[$type])
            ->whereIn('public_id', $publicIds)
            ->where('status', true)
            ->whereNull('deleted_at')
            ->where('video_upload_type', '<>', 'Vimeo')
            ->where('trailer_url_type', '<>', 'Vimeo');
        if ($type === 'movie') {
            $targets->where('type', 'movie');
        }

        return $targets->count();
    }

    public function pluckTargetIdsByPublicIds(string $table, array $publicIds): Collection
    {
        return DB::table($table)->whereIn('public_id', $publicIds)->pluck('id', 'public_id');
    }

    public function pluckPublicIdsByTargetIds(string $table, array $internalIds): Collection
    {
        return DB::table($table)->whereIn('id', $internalIds)->pluck('public_id', 'id');
    }
}
