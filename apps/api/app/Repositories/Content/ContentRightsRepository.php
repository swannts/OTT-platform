<?php

namespace App\Repositories\Content;

use App\Contracts\Repositories\ContentRightsRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Entertainment\Models\Entertainment;
use Modules\Episode\Models\Episode;
use Modules\Video\Models\Video;

final class ContentRightsRepository implements ContentRightsRepositoryInterface
{
    public const MODELS = [
        'entertainment' => Entertainment::class,
        'episode' => Episode::class,
        'video' => Video::class,
    ];

    public function paginateContracts(array $filters): LengthAwarePaginator
    {
        $query = DB::table('content_rights_contracts')->orderBy('rights_end_date')->orderByDesc('id');
        if (! empty($filters['content_type'])) {
            $query->where('content_type', $filters['content_type']);
        }
        if (! empty($filters['content_id'])) {
            $query->where('content_id', $filters['content_id']);
        }
        if (! empty($filters['expiring_days'])) {
            $query->where('status', 'active')
                ->whereNotNull('rights_end_date')
                ->whereBetween('rights_end_date', [today(), today()->addDays((int) $filters['expiring_days'])]);
        }

        return $query->paginate((int) ($filters['per_page'] ?? 50));
    }

    public function findById(int $contractId): ?object
    {
        return DB::table('content_rights_contracts')->where('id', $contractId)->first();
    }

    public function findByIdForUpdate(int $contractId): ?object
    {
        return DB::table('content_rights_contracts')->where('id', $contractId)->lockForUpdate()->first();
    }

    public function insertGetId(array $attributes): int
    {
        return DB::table('content_rights_contracts')->insertGetId($attributes);
    }

    public function updateById(int $contractId, array $attributes): void
    {
        DB::table('content_rights_contracts')->where('id', $contractId)->update($attributes);
    }

    public function findOverlappingActiveCandidates(
        string $contentType,
        string $contentId,
        ?string $startDate,
        ?string $endDate,
        ?int $exceptContractId = null
    ): Collection {
        return DB::table('content_rights_contracts')
            ->where('content_type', $contentType)
            ->where('content_id', $contentId)
            ->where('status', 'active')
            ->when($exceptContractId, fn ($query) => $query->where('id', '!=', $exceptContractId))
            ->where(fn ($query) => $query->whereNull('rights_end_date')->orWhere('rights_end_date', '>=', $startDate ?? '1000-01-01'))
            ->where(fn ($query) => $query->whereNull('rights_start_date')->orWhere('rights_start_date', '<=', $endDate ?? '9999-12-31'))
            ->get(['id', 'territory_codes', 'contract_reference']);
    }

    public function ensureContentExists(string $contentType, string $contentId, bool $lock = false): void
    {
        $model = self::MODELS[$contentType] ?? null;
        abort_unless($model !== null, 404);
        $query = $model::query();
        if ($lock) {
            $query->lockForUpdate();
        }
        $query->findOrFail($contentId);
    }
}
