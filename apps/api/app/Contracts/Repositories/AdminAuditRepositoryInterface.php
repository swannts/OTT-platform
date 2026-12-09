<?php

namespace App\Contracts\Repositories;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface AdminAuditRepositoryInterface
{
    public function paginate(array $filters, int $perPage): LengthAwarePaginator;

    public function chunkExport(array $filters, int $chunkSize, callable $callback): void;
}
