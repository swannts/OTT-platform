<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class AdminMediaSavedSearchController extends Controller
{
    private const FILTER_KEYS = 'search,status,provider,category,quality_status,resolution,language,attached,uploaded_from,uploaded_to,sort,sort_dir';

    public function index(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.view'), 403);

        $ownerId = (string) $request->user()->getKey();
        $searches = DB::table('admin_media_saved_searches as saved')
            ->leftJoin('users', 'users.id', '=', 'saved.user_id')
            ->where(fn ($query) => $query->where('saved.user_id', $ownerId)->orWhere('saved.is_shared', true))
            ->orderBy('saved.name')->get(['saved.id', 'saved.user_id', 'saved.name', 'saved.filters', 'saved.is_shared', 'saved.created_at', 'saved.updated_at', 'users.first_name', 'users.last_name']);

        return response()->json(['data' => $searches->map(static fn (object $search): array => [
            'id' => (string) $search->id,
            'name' => $search->name,
            'filters' => is_array($search->filters) ? $search->filters : json_decode((string) $search->filters, true),
            'is_shared' => (bool) $search->is_shared,
            'owned_by_me' => (string) $search->user_id === $ownerId,
            'owner_name' => trim((string) ($search->first_name ?? '').' '.(string) ($search->last_name ?? '')) ?: 'Staff member',
            'created_at' => $search->created_at,
            'updated_at' => $search->updated_at,
        ])->values()]);
    }

    public function store(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.view'), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:80'],
            'filters' => ['required', 'array:'.self::FILTER_KEYS],
            'is_shared' => ['sometimes', 'boolean'],
            'filters.search' => ['sometimes', 'nullable', 'string', 'max:120'],
            'filters.status' => ['sometimes', 'nullable', Rule::in(['uploaded', 'queued', 'processing', 'ready', 'failed'])],
            'filters.provider' => ['sometimes', 'nullable', Rule::in(['local', 'bunny'])],
            'filters.category' => ['sometimes', 'nullable', Rule::in(['movie', 'episode', 'trailer', 'teaser', 'standalone_video', 'promotional_video', 'audio', 'subtitle', 'poster', 'backdrop', 'thumbnail', 'artwork', 'other', 'video'])],
            'filters.quality_status' => ['sometimes', 'nullable', Rule::in(['pending_inspection', 'technical_failed', 'awaiting_manual_review', 'approved', 'rejected', 'reprocessing_required'])],
            'filters.resolution' => ['sometimes', 'nullable', 'regex:/^(sd|hd|fhd|4k|uhd|\d{2,5}x\d{2,5})$/i'],
            'filters.language' => ['sometimes', 'nullable', 'string', 'max:12', 'regex:/^[A-Za-z0-9-]+$/'],
            'filters.attached' => ['sometimes', 'nullable', 'boolean'],
            'filters.uploaded_from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'filters.uploaded_to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'filters.sort' => ['sometimes', 'nullable', Rule::in(['created_at', 'original_name', 'size_bytes', 'status', 'duration'])],
            'filters.sort_dir' => ['sometimes', 'nullable', Rule::in(['asc', 'desc'])],
        ]);

        $name = trim($data['name']);
        abort_if(mb_strlen($name) < 2, 422, 'Saved search names must contain at least two non-space characters.');
        $isShared = (bool) ($data['is_shared'] ?? false);
        abort_if($isShared && ! ExplicitPermission::allows($request->user(), 'media.saved_searches.share'), 403);
        $filters = array_filter($data['filters'], static fn (mixed $value): bool => $value !== null && $value !== '');
        if (isset($filters['uploaded_from'], $filters['uploaded_to']) && $filters['uploaded_to'] < $filters['uploaded_from']) {
            throw ValidationException::withMessages(['filters.uploaded_to' => 'The end date must be on or after the start date.']);
        }
        $now = now('UTC');
        $id = (string) Str::uuid7();

        try {
            DB::transaction(function () use ($request, $audit, $id, $name, $filters, $isShared, $now): void {
                DB::table('admin_media_saved_searches')->insert([
                    'id' => $id,
                    'user_id' => $request->user()->getKey(),
                    'name' => $name,
                    'filters' => json_encode($filters, JSON_THROW_ON_ERROR),
                    'is_shared' => $isShared,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                if ($isShared) {
                    $audit->record($request->user(), 'media.saved_search.shared', 'admin_media_saved_search', $id,
                        null, ['is_shared' => true]);
                }
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'You already have a saved search with this name.']);
        }

        return response()->json(['data' => ['id' => $id, 'name' => $name, 'filters' => $filters, 'is_shared' => $isShared, 'owned_by_me' => true, 'created_at' => $now]], 201);
    }

    public function updateSharing(Request $request, string $savedSearchId, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.saved_searches.share'), 403);
        $data = $request->validate(['is_shared' => ['required', 'boolean']]);

        $saved = DB::transaction(function () use ($request, $savedSearchId, $data, $audit): object {
            $saved = DB::table('admin_media_saved_searches')->where('id', $savedSearchId)
                ->where('user_id', $request->user()->getKey())->lockForUpdate()->first();
            abort_if(! $saved, 404);
            $before = (bool) $saved->is_shared;
            $shared = (bool) $data['is_shared'];
            if ($before !== $shared) {
                DB::table('admin_media_saved_searches')->where('id', $savedSearchId)->update([
                    'is_shared' => $shared,
                    'updated_at' => now('UTC'),
                ]);
                $audit->record($request->user(), 'media.saved_search.sharing_updated', 'admin_media_saved_search', $savedSearchId,
                    ['is_shared' => $before], ['is_shared' => $shared]);
                $saved->is_shared = $shared;
            }
            return $saved;
        });

        return response()->json(['data' => ['id' => (string) $saved->id, 'is_shared' => (bool) $saved->is_shared, 'owned_by_me' => true]]);
    }

    public function destroy(Request $request, string $savedSearchId, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.view'), 403);
        DB::transaction(function () use ($request, $savedSearchId, $audit): void {
            $saved = DB::table('admin_media_saved_searches')->where('id', $savedSearchId)
                ->where('user_id', $request->user()->getKey())->lockForUpdate()->first();
            abort_if(! $saved, 404);
            DB::table('admin_media_saved_searches')->where('id', $savedSearchId)->delete();
            $audit->record($request->user(), 'media.saved_search.deleted', 'admin_media_saved_search', $savedSearchId,
                ['name' => $saved->name, 'is_shared' => (bool) $saved->is_shared], null);
        });

        return response()->json(['data' => ['id' => $savedSearchId, 'deleted' => true]]);
    }
}
