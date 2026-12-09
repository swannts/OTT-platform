<?php

namespace App\Services\Content;

use App\Contracts\Repositories\ContentArchiveRepositoryInterface;
use App\Contracts\Services\AdminContentArchiveServiceInterface;
use App\Models\AdminAuditLog;
use App\Models\User;
use App\Services\Cache\ApiCacheInvalidationService;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Entertainment\Models\Entertainment;
use Modules\Episode\Models\Episode;
use Modules\Video\Models\Video;

final class AdminContentArchiveService implements AdminContentArchiveServiceInterface
{
    public function __construct(
        private readonly ?ContentArchiveRepositoryInterface $archives = null,
    ) {}

    /** @var array<string, class-string<Model>> */
    private const MODELS = [
        'entertainment' => Entertainment::class,
        'episode' => Episode::class,
        'video' => Video::class,
    ];

    public function listArchived(array $filters): array
    {
        $repo = $this->archives ?? app(ContentArchiveRepositoryInterface::class);
        $page = $repo->paginateActiveArchives($filters['content_type'] ?? null, (int) ($filters['per_page'] ?? 20));
        $archives = collect($page->items());
        $content = $repo->loadArchivedContentMap($archives, self::MODELS);
        $actors = $repo->loadActorsMap($archives);

        $items = $archives->map(function (object $archive) use ($content, $actors): array {
            $item = $content->get($archive->content_type)?->get((string) $archive->content_id);
            $actor = $actors->get($archive->archived_by);

            return [
                'id' => $archive->id,
                'content_type' => $archive->content_type,
                'content_id' => $archive->content_id,
                'title' => $item?->getAttribute('name') ?? '[Content record unavailable]',
                'title_bn' => $item?->getAttribute('name_bn'),
                'item_type' => $archive->content_type === 'episode' ? 'episode' : $item?->getAttribute('type'),
                'archived_by' => $actor ? (trim(($actor->first_name ?? '').' '.($actor->last_name ?? '')) ?: $actor->email) : 'Former staff member',
                'archived_at' => $archive->archived_at,
                'archive_reason' => $archive->archive_reason,
                'previously_published' => (bool) $archive->previous_status,
            ];
        })->values()->all();

        return [
            'items' => $items,
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ];
    }

    public function search(string $type, string $search): array
    {
        $model = $this->modelFor($type);

        $columns = ['id', 'name', 'name_bn', 'release_date', 'poster_url'];
        if ($type !== 'episode') $columns[] = 'type';

        return $model::query()
            ->where('status', true)
            ->when($type === 'video', fn ($query) => $query->where('type', 'video'))
            ->where(function ($query) use ($search): void {
                $query->where('name', 'like', '%'.$search.'%')
                    ->orWhere('name_bn', 'like', '%'.$search.'%')
                    ->orWhere('id', $search);
            })
            ->orderBy('name')
            ->limit(25)
            ->get($columns)
            ->map(fn (Model $item): array => [
                'id' => (string) $item->getKey(),
                'name' => $item->getAttribute('name'),
                'name_bn' => $item->getAttribute('name_bn'),
                'type' => $type === 'episode' ? 'episode' : $item->getAttribute('type'),
                'release_date' => $this->dateString($item->getAttribute('release_date')),
                'poster_url' => $item->getAttribute('poster_url'),
            ])->values()->all();
    }

    public function archive(User $actor, string $type, string $contentId, string $reason, ?string $requestId = null): object
    {
        return $this->archiveMany($actor, $type, [$contentId], $reason, $requestId)[0];
    }

    /** @param array<int, string> $contentIds
     *  @return array<int, object>
     */
    public function archiveMany(User $actor, string $type, array $contentIds, string $reason, ?string $requestId = null): array
    {
        $reason = trim($reason);
        abort_if(mb_strlen($reason) < 8, 422, 'A meaningful archive reason is required.');
        $contentIds = array_values(array_unique(array_map('strval', $contentIds)));
        abort_if($contentIds === [] || count($contentIds) > 25, 422, 'Select between one and 25 content records.');
        sort($contentIds, SORT_STRING);
        $model = $this->modelFor($type);

        return DB::transaction(function () use ($actor, $type, $contentIds, $reason, $requestId, $model): array {
            $contents = $model::query()->whereKey($contentIds)->orderBy('id')->lockForUpdate()->get()->keyBy(fn (Model $item): string => (string) $item->getKey());
            abort_if($contents->count() !== count($contentIds), 404, 'One or more selected content records are unavailable.');

            foreach ($contentIds as $contentId) {
                $content = $contents->get($contentId);
                abort_unless($type !== 'video' || $content->getAttribute('type') === 'video', 404);
                abort_unless((bool) $content->getAttribute('status'), 409, 'Only published content can be archived through this workflow.');
                if ($type === 'entertainment' && in_array($content->getAttribute('type'), ['tvshow', 'tv_show'], true)) {
                    $hasPublishedEpisodes = Episode::query()->where('entertainment_id', $content->getKey())->where('status', true)->exists();
                    abort_if($hasPublishedEpisodes, 409, 'Archive or unpublish the series episodes before archiving their parent series.');
                }

                $activeArchive = DB::table('admin_content_archive_events')
                    ->where('content_type', $type)->where('content_id', (string) $content->getKey())
                    ->whereNull('restored_at')->lockForUpdate()->exists();
                abort_if($activeArchive, 409, 'Selected content already includes an archived record.');
            }

            $now = now('UTC');
            $records = [];
            foreach ($contentIds as $contentId) {
                $content = $contents->get($contentId);
                $id = (string) Str::uuid7();
                $beforeStatus = (bool) $content->getAttribute('status');
                $content->forceFill(['status' => false])->save();
                DB::table('admin_content_archive_events')->insert([
                    'id' => $id, 'content_type' => $type, 'content_id' => (string) $content->getKey(),
                    'previous_status' => $beforeStatus, 'archive_reason' => $reason,
                    'archived_by' => $actor->getKey(), 'archived_at' => $now,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                $this->audit($actor, 'content.archived', $type, (string) $content->getKey(), $id, $requestId,
                    ['status' => $beforeStatus], ['status' => false, 'reason' => $reason, 'bulk' => count($contentIds) > 1]);
                $records[] = DB::table('admin_content_archive_events')->where('id', $id)->first();
            }

            DB::afterCommit(function () use ($type, $contents): void {
                $cache = app(ApiCacheInvalidationService::class);
                foreach ($contents as $content) $cache->invalidateContentDetails($type, (string) $content->getKey());
                $cache->clearSearchV3();
            });

            return $records;
        }, 3);
    }

    public function restore(User $actor, string $archiveId, string $reason, ?string $requestId = null): object
    {
        $reason = trim($reason);
        abort_if(mb_strlen($reason) < 8, 422, 'A meaningful restoration reason is required.');
        return DB::transaction(function () use ($actor, $archiveId, $reason, $requestId): object {
            $archive = DB::table('admin_content_archive_events')->where('id', $archiveId)->lockForUpdate()->first();
            abort_if(! $archive, 404);
            abort_if($archive->restored_at !== null, 409, 'This archived item has already been restored.');
            $model = $this->modelFor($archive->content_type);
            $content = $model::query()->whereKey($archive->content_id)->lockForUpdate()->firstOrFail();
            abort_if((bool) $content->getAttribute('status'), 409, 'Content changed after it was archived; resolve the current publication state first.');

            $now = now('UTC');
            DB::table('admin_content_archive_events')->where('id', $archiveId)->whereNull('restored_at')->update([
                'restored_by' => $actor->getKey(), 'restore_reason' => $reason,
                'restored_at' => $now, 'updated_at' => $now,
            ]);
            $this->audit($actor, 'content.archive.restored_as_draft', $archive->content_type, $archive->content_id, $archiveId, $requestId,
                ['archived' => true, 'status' => false], ['archived' => false, 'status' => false, 'reason' => $reason]);
            DB::afterCommit(function () use ($archive): void {
                $cache = app(ApiCacheInvalidationService::class);
                $cache->invalidateContentDetails($archive->content_type, $archive->content_id);
                $cache->clearSearchV3();
            });

            return DB::table('admin_content_archive_events')->where('id', $archiveId)->first();
        }, 3);
    }

    private function modelFor(string $type): string
    {
        return self::MODELS[$type] ?? abort(404);
    }

    private function dateString(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return is_string($value) && $value !== '' ? substr($value, 0, 10) : null;
    }

    private function audit(User $actor, string $action, string $type, string $contentId, string $archiveId, ?string $requestId, array $before, array $after): void
    {
        AdminAuditLog::query()->create([
            'actor_id' => $actor->getKey(), 'action' => $action,
            'resource_type' => 'catalog_content', 'resource_id' => $contentId,
            'request_id' => $requestId, 'before_values' => $before,
            'after_values' => $after + ['content_type' => $type, 'archive_event_id' => $archiveId],
            'outcome' => 'success', 'created_at' => now('UTC'),
        ]);
    }
}
