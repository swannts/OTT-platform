<?php

namespace App\Repositories\Content;

use App\Contracts\Repositories\ContentAcquisitionRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ContentAcquisitionRepository implements ContentAcquisitionRepositoryInterface
{
    public function paginateLicensors(array $filters): LengthAwarePaginator
    {
        $query = DB::table('content_acquisition_licensors')->orderBy('legal_name')->orderBy('id');
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(fn ($builder) => $builder
                ->where('legal_name', 'like', '%'.$search.'%')
                ->orWhere('display_name', 'like', '%'.$search.'%')
                ->orWhere('primary_contact_email', 'like', '%'.$search.'%'));
        }

        return $query->paginate((int) ($filters['per_page'] ?? 50));
    }

    public function findLicensorById(string $id, bool $lock = false): ?object
    {
        $query = DB::table('content_acquisition_licensors')->where('id', $id);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    public function insertLicensor(array $attributes): void
    {
        DB::table('content_acquisition_licensors')->insert($attributes);
    }

    public function updateLicensor(string $id, array $attributes): void
    {
        DB::table('content_acquisition_licensors')->where('id', $id)->update($attributes);
    }

    public function paginateOpportunities(array $filters): LengthAwarePaginator
    {
        $query = DB::table('content_acquisition_opportunities as opportunities')
            ->join('content_acquisition_licensors as licensors', 'licensors.id', '=', 'opportunities.licensor_id')
            ->select('opportunities.*', 'licensors.legal_name as licensor_name', 'licensors.display_name as licensor_display_name')
            ->orderByDesc('opportunities.updated_at')
            ->orderBy('opportunities.id');

        if (! empty($filters['stage'])) {
            $query->where('opportunities.stage', $filters['stage']);
        }
        if (! empty($filters['content_type'])) {
            $query->where('opportunities.content_type', $filters['content_type']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(fn ($builder) => $builder
                ->where('opportunities.content_title', 'like', '%'.$search.'%')
                ->orWhere('opportunities.content_title_bn', 'like', '%'.$search.'%')
                ->orWhere('licensors.legal_name', 'like', '%'.$search.'%')
                ->orWhere('licensors.display_name', 'like', '%'.$search.'%'));
        }

        return $query->paginate((int) ($filters['per_page'] ?? 50));
    }

    public function findOpportunityById(string $id, bool $lock = false): ?object
    {
        $query = DB::table('content_acquisition_opportunities')->where('id', $id);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    public function findOpportunityWithLicensor(string $id): ?object
    {
        return DB::table('content_acquisition_opportunities as opportunities')
            ->join('content_acquisition_licensors as licensors', 'licensors.id', '=', 'opportunities.licensor_id')
            ->select('opportunities.*', 'licensors.legal_name as licensor_name', 'licensors.display_name as licensor_display_name')
            ->where('opportunities.id', $id)
            ->first();
    }

    public function insertOpportunity(array $attributes): void
    {
        DB::table('content_acquisition_opportunities')->insert($attributes);
    }

    public function updateOpportunity(string $id, array $attributes): void
    {
        DB::table('content_acquisition_opportunities')->where('id', $id)->update($attributes);
    }

    public function getNegotiationHistory(string $opportunityId): Collection
    {
        return DB::table('content_acquisition_negotiation_logs as logs')
            ->leftJoin('users', 'users.id', '=', 'logs.recorded_by')
            ->leftJoin('admin_tasks as tasks', 'tasks.id', '=', 'logs.follow_up_task_id')
            ->where('logs.opportunity_id', $opportunityId)
            ->orderByDesc('logs.created_at')
            ->orderByDesc('logs.id')
            ->limit(100)
            ->get([
                'logs.id',
                'logs.contact_method',
                'logs.summary',
                'logs.follow_up',
                'logs.follow_up_task_id',
                'logs.created_at',
                'tasks.created_by as task_creator_id',
                'tasks.assigned_to as task_assignee_id',
                DB::raw("NULLIF(TRIM(CONCAT(COALESCE(users.first_name, ''), ' ', COALESCE(users.last_name, ''))), '') as recorder_name"),
            ]);
    }

    public function findNegotiationByIdempotencyKey(string $opportunityId, string $idempotencyKey): ?object
    {
        return DB::table('content_acquisition_negotiation_logs')
            ->where('opportunity_id', $opportunityId)
            ->where('idempotency_key', $idempotencyKey)
            ->first([
                'id', 'opportunity_id', 'idempotency_key', 'request_hash',
                'contact_method', 'summary', 'follow_up', 'follow_up_task_id',
                'created_at', 'updated_at',
            ]);
    }

    public function insertNegotiationLog(array $attributes): void
    {
        DB::table('content_acquisition_negotiation_logs')->insert($attributes);
    }

    public function findNegotiationLogById(string $id): ?object
    {
        return DB::table('content_acquisition_negotiation_logs')
            ->where('id', $id)
            ->first([
                'id', 'opportunity_id', 'contact_method', 'summary',
                'follow_up', 'follow_up_task_id', 'created_at', 'updated_at',
            ]);
    }
}
