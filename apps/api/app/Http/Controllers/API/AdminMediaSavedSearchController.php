<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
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

        $searches = DB::table('admin_media_saved_searches')->where('user_id', $request->user()->getKey())
            ->orderBy('name')->get(['id', 'name', 'filters', 'created_at', 'updated_at']);

        return response()->json(['data' => $searches->map(static fn (object $search): array => [
            'id' => (string) $search->id,
            'name' => $search->name,
            'filters' => is_array($search->filters) ? $search->filters : json_decode((string) $search->filters, true),
            'created_at' => $search->created_at,
            'updated_at' => $search->updated_at,
        ])->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.view'), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:80'],
            'filters' => ['required', 'array:'.self::FILTER_KEYS],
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
        $filters = array_filter($data['filters'], static fn (mixed $value): bool => $value !== null && $value !== '');
        if (isset($filters['uploaded_from'], $filters['uploaded_to']) && $filters['uploaded_to'] < $filters['uploaded_from']) {
            throw ValidationException::withMessages(['filters.uploaded_to' => 'The end date must be on or after the start date.']);
        }
        $now = now('UTC');
        $id = (string) Str::uuid7();

        try {
            DB::table('admin_media_saved_searches')->insert([
                'id' => $id,
                'user_id' => $request->user()->getKey(),
                'name' => $name,
                'filters' => json_encode($filters, JSON_THROW_ON_ERROR),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'You already have a saved search with this name.']);
        }

        return response()->json(['data' => ['id' => $id, 'name' => $name, 'filters' => $filters, 'created_at' => $now]], 201);
    }

    public function destroy(Request $request, string $savedSearchId): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.view'), 403);
        $deleted = DB::table('admin_media_saved_searches')->where('id', $savedSearchId)
            ->where('user_id', $request->user()->getKey())->delete();
        abort_if($deleted !== 1, 404);

        return response()->json(['data' => ['id' => $savedSearchId, 'deleted' => true]]);
    }
}
