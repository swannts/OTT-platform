<?php

namespace App\Repositories\Rbac;

use App\Contracts\Repositories\AdminAuditRepositoryInterface;
use App\Models\AdminAuditLog;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

class AdminAuditRepository implements AdminAuditRepositoryInterface
{
    public function paginate(array $filters, int $perPage): LengthAwarePaginator
    {
        return $this->filteredQuery($filters)
            ->with('actor:id,first_name,last_name,email')
            ->latest('created_at')
            ->paginate($perPage);
    }

    public function chunkExport(array $filters, int $chunkSize, callable $callback): void
    {
        $this->filteredQuery($filters)->orderBy('id')->chunkById($chunkSize, $callback);
    }

    private function filteredQuery(array $filters): Builder
    {
        $query = AdminAuditLog::query();

        foreach (['actor_id', 'action', 'resource_type', 'resource_id', 'outcome'] as $filter) {
            if (isset($filters[$filter]) && $filters[$filter] !== '') {
                $query->where($filter, $filters[$filter]);
            }
        }

        if (! empty($filters['from'])) {
            $query->whereDate('created_at', '>=', Carbon::parse($filters['from'])->toDateString());
        }
        if (! empty($filters['to'])) {
            $query->whereDate('created_at', '<=', Carbon::parse($filters['to'])->toDateString());
        }

        return $query;
    }
}
