<?php

namespace App\Services\Media;

use App\Contracts\Repositories\MediaSavedSearchRepositoryInterface;
use App\Contracts\Services\AdminMediaSavedSearchServiceInterface;
use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AdminMediaSavedSearchService implements AdminMediaSavedSearchServiceInterface
{
    public function __construct(
        private readonly MediaSavedSearchRepositoryInterface $repository,
        private readonly AdminAuditLogger $audit,
    ) {
    }

    public function index(User $actor): Collection
    {
        $ownerId = (string) $actor->getKey();

        return $this->repository->listVisibleForUser($ownerId)->map(static fn (object $search): array => [
            'id' => (string) $search->id,
            'name' => $search->name,
            'filters' => is_array($search->filters) ? $search->filters : json_decode((string) $search->filters, true),
            'is_shared' => (bool) $search->is_shared,
            'owned_by_me' => (string) $search->user_id === $ownerId,
            'owner_name' => trim((string) ($search->first_name ?? '').' '.(string) ($search->last_name ?? '')) ?: 'Staff member',
            'created_at' => $search->created_at,
            'updated_at' => $search->updated_at,
        ])->values();
    }

    public function store(User $actor, array $data): array
    {
        $name = trim($data['name']);
        abort_if(mb_strlen($name) < 2, 422, 'Saved search names must contain at least two non-space characters.');
        $isShared = (bool) ($data['is_shared'] ?? false);
        abort_if($isShared && ! ExplicitPermission::allows($actor, Permissions::MEDIA_SAVED_SEARCHES_SHARE), 403);

        $filters = array_filter($data['filters'], static fn (mixed $value): bool => $value !== null && $value !== '');
        if (isset($filters['uploaded_from'], $filters['uploaded_to']) && $filters['uploaded_to'] < $filters['uploaded_from']) {
            throw ValidationException::withMessages(['filters.uploaded_to' => 'The end date must be on or after the start date.']);
        }

        $now = now('UTC');
        $id = (string) Str::uuid7();

        try {
            DB::transaction(function () use ($actor, $id, $name, $filters, $isShared, $now): void {
                $this->repository->insert([
                    'id' => $id,
                    'user_id' => $actor->getKey(),
                    'name' => $name,
                    'filters' => json_encode($filters, JSON_THROW_ON_ERROR),
                    'is_shared' => $isShared,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                if ($isShared) {
                    $this->audit->record($actor, 'media.saved_search.shared', 'admin_media_saved_search', $id, null, ['is_shared' => true]);
                }
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'You already have a saved search with this name.']);
        }

        return [
            'id' => $id,
            'name' => $name,
            'filters' => $filters,
            'is_shared' => $isShared,
            'owned_by_me' => true,
            'created_at' => $now,
        ];
    }

    public function updateSharing(User $actor, string $savedSearchId, bool $isShared): array
    {
        $saved = DB::transaction(function () use ($actor, $savedSearchId, $isShared): object {
            $saved = $this->repository->findOwnedForUpdate($savedSearchId, (string) $actor->getKey());
            abort_if(! $saved, 404);
            $before = (bool) $saved->is_shared;
            if ($before !== $isShared) {
                $this->repository->updateSharing($savedSearchId, $isShared);
                $this->audit->record(
                    $actor,
                    'media.saved_search.sharing_updated',
                    'admin_media_saved_search',
                    $savedSearchId,
                    ['is_shared' => $before],
                    ['is_shared' => $isShared]
                );
                $saved->is_shared = $isShared;
            }

            return $saved;
        });

        return [
            'id' => (string) $saved->id,
            'is_shared' => (bool) $saved->is_shared,
            'owned_by_me' => true,
        ];
    }

    public function destroy(User $actor, string $savedSearchId): array
    {
        DB::transaction(function () use ($actor, $savedSearchId): void {
            $saved = $this->repository->findOwnedForUpdate($savedSearchId, (string) $actor->getKey());
            abort_if(! $saved, 404);
            $this->repository->deleteById($savedSearchId);
            $this->audit->record(
                $actor,
                'media.saved_search.deleted',
                'admin_media_saved_search',
                $savedSearchId,
                ['name' => $saved->name, 'is_shared' => (bool) $saved->is_shared],
                null
            );
        });

        return ['id' => $savedSearchId, 'deleted' => true];
    }
}
