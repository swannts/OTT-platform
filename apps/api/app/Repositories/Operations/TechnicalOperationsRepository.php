<?php

namespace App\Repositories\Operations;

use App\Contracts\Repositories\TechnicalOperationsRepositoryInterface;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class TechnicalOperationsRepository implements TechnicalOperationsRepositoryInterface
{
    public function paginateOperationsEvents(?string $severity, int $perPage): LengthAwarePaginator
    {
        abort_unless(Schema::hasTable('operations_events'), 503, 'Sanitized operations event storage is not configured.');

        $query = DB::table('operations_events')->orderByDesc('created_at')->orderByDesc('id');
        if ($severity !== null) {
            $query->where('severity', $severity);
        }

        return $query->paginate($perPage);
    }

    public function paginateFailedJobs(int $perPage): LengthAwarePaginator
    {
        abort_unless(Schema::hasTable('failed_jobs'), 503, 'Failed job storage is not configured.');

        return DB::table('failed_jobs')->orderByDesc('failed_at')->paginate($perPage);
    }

    public function findFailedJobByIdentifier(string $jobIdentifier): ?object
    {
        abort_unless(Schema::hasTable('failed_jobs'), 503, 'Failed job storage is not configured.');

        $record = DB::table('failed_jobs')->where('uuid', $jobIdentifier)->first();
        if ($record === null && ctype_digit($jobIdentifier)) {
            $record = DB::table('failed_jobs')->where('id', (int) $jobIdentifier)->first();
        }

        return $record;
    }

    public function paginateIncidents(array $filters): LengthAwarePaginator
    {
        $query = DB::table('operations_incidents')->orderByDesc('created_at');
        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (isset($filters['severity'])) {
            $query->where('severity', $filters['severity']);
        }
        if (isset($filters['service'])) {
            $query->whereJsonContains('affected_services', $filters['service']);
        }

        return $query->paginate((int) ($filters['per_page'] ?? 25));
    }

    public function insertIncident(array $attributes): int
    {
        return DB::table('operations_incidents')->insertGetId($attributes);
    }

    public function findIncidentById(int $incidentId, bool $lock = false): ?object
    {
        $query = DB::table('operations_incidents')->where('id', $incidentId);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    public function updateIncident(int $incidentId, array $attributes): void
    {
        DB::table('operations_incidents')->where('id', $incidentId)->update($attributes);
    }

    public function findActiveIncidentAssignee(int $userId): ?object
    {
        return User::query()->whereKey($userId)->where('status', 1)->where('is_banned', 0)->first();
    }

    public function getIncidentRecipientsExcluding(int $actorId): EloquentCollection
    {
        return User::query()->where('status', 1)->where('is_banned', 0)
            ->where('users.id', '<>', $actorId)
            ->whereHas('roles', fn ($roles) => $roles->where('roles.is_admin_role', true)->where('roles.is_active', true)
                ->whereHas('permissions', fn ($permissions) => $permissions->where('permissions.name', 'operations.incidents.manage')))
            ->get();
    }
}
