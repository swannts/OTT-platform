<?php

namespace App\Services\Rbac;

use App\Contracts\Repositories\AdminAuditRepositoryInterface;
use App\Contracts\Services\AdminAuditServiceInterface;
use App\Models\AdminAuditLog;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminAuditService implements AdminAuditServiceInterface
{
    public function __construct(
        private readonly AdminAuditRepositoryInterface $repository,
    ) {
    }

    public function index(array $filters): array
    {
        $perPage = min(max((int) ($filters['per_page'] ?? 25), 1), 100);
        $logs = $this->repository->paginate($filters, $perPage);

        return [
            'data' => collect($logs->items())->map(fn (AdminAuditLog $log): array => [
                'id' => $log->id,
                'actor' => $log->actor ? [
                    'id' => $log->actor->id,
                    'name' => trim(($log->actor->first_name ?? '').' '.($log->actor->last_name ?? '')) ?: $log->actor->email,
                ] : null,
                'action' => $log->action,
                'resource_type' => $log->resource_type,
                'resource_id' => $log->resource_id,
                'request_id' => $log->request_id,
                'before' => $log->before_values,
                'after' => $log->after_values,
                'outcome' => $log->outcome,
                'created_at' => $log->created_at?->toIso8601String(),
            ])->values(),
            'meta' => [
                'current_page' => $logs->currentPage(),
                'last_page' => $logs->lastPage(),
                'per_page' => $logs->perPage(),
                'total' => $logs->total(),
            ],
        ];
    }

    public function export(array $filters): StreamedResponse
    {
        return response()->streamDownload(function () use ($filters): void {
            $stream = fopen('php://output', 'w');
            fputcsv($stream, ['id', 'actor_id', 'action', 'resource_type', 'resource_id', 'request_id', 'before', 'after', 'outcome', 'created_at']);
            $this->repository->chunkExport($filters, 500, function ($logs) use ($stream): void {
                foreach ($logs as $log) {
                    fputcsv($stream, [
                        $log->id,
                        $log->actor_id,
                        $log->action,
                        $log->resource_type,
                        $log->resource_id,
                        $log->request_id,
                        json_encode($log->before_values),
                        json_encode($log->after_values),
                        $log->outcome,
                        $log->created_at?->toIso8601String(),
                    ]);
                }
            });
            fclose($stream);
        }, 'admin-audit-'.now('UTC')->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
