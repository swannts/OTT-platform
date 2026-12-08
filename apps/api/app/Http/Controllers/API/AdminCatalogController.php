<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Jobs\RunCatalogImportJob;
use App\Services\Content\AdminCatalogSupport;
use App\Services\Content\CatalogImportPreflightService;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Entertainment\Models\Entertainment;

class AdminCatalogController extends Controller
{
    public function __construct(
        private readonly AdminCatalogSupport $support,
    ) {}
    // -------------------------------------------------------------------------
    // Entertainments (Movies & TV Shows)
    // -------------------------------------------------------------------------

    public function entertainments(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.view'), 403);

        $filters = $request->validate([
            'search' => ['sometimes', 'string', 'max:120'],
            'type' => ['sometimes', 'string', Rule::in(['movie', 'tvshow'])],
            'status' => ['sometimes', 'string', Rule::in(['draft', 'published'])],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Entertainment::query()->with('plan:id,name,level');

        if (! empty($filters['search'])) {
            $term = $this->support->likeTerm($filters['search']);
            $query->where(fn (Builder $builder) => $builder
                ->where('name', 'like', $term)
                ->orWhere('name_bn', 'like', $term)
                ->orWhere('slug', 'like', $term));
        }
        if (isset($filters['type'])) {
            $query->where('type', $filters['type']);
        }
        if (isset($filters['status'])) {
            $query->where('status', $filters['status'] === 'published');
        }

        $query->orderByDesc('updated_at')->orderBy('entertainments.id');

        $items = $query->paginate($filters['per_page'] ?? 25)->withQueryString();
        $reviewStatuses = $this->support->latestReviewStatuses('entertainment', $items->getCollection()->map(fn (Entertainment $e): string => (string) $e->getKey()));

        return response()->json([
            'data' => $items->getCollection()->map(fn (Entertainment $item): array => $this->entertainmentPayload($item) + [
                'review_status' => $reviewStatuses->get((string) $item->getKey())?->status,
            ])->values(),
            'meta' => $this->support->paginationMeta($items),
        ]);
    }

    public function storeEntertainment(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.create'), 403);

        $data = $this->validatedEntertainmentData($request);
        $this->support->authorizeMediaAssetAssignment($request, $data);
        $genreIds = $data['genre_ids'] ?? [];
        $talentIds = $data['talent_ids'] ?? [];
        unset($data['genre_ids'], $data['talent_ids']);
        $this->support->validateAccessRequirements(
            $data['movie_access'] ?? 'free',
            $data['plan_id'] ?? null,
            $data['price'] ?? null,
            $data['purchase_type'] ?? null,
            $data['available_for'] ?? null,
            $data['access_duration'] ?? null,
        );

        $entertainment = DB::transaction(function () use ($request, $data, $genreIds, $talentIds, $audit): Entertainment {
            $this->support->assertReadyMediaAsset($data['media_asset_id'] ?? null);
            $entertainment = new Entertainment();
            $slug = $data['slug'] ?? Str::slug(trim($data['name']));
            $entertainment->forceFill($data + [
                'slug' => $slug,
                'status' => false,
                'created_by' => $request->user()->getKey(),
                'updated_by' => $request->user()->getKey(),
            ]);
            $entertainment->save();
            $this->syncEntertainmentAssignments($entertainment, $genreIds, $talentIds, (int) $request->user()->getKey());

            $audit->record(
                $request->user(),
                'entertainment.draft.created',
                Entertainment::class,
                $entertainment->getKey(),
                null,
                $this->entertainmentAuditSummary($entertainment),
            );

            return $entertainment;
        });

        return response()->json(['data' => $this->entertainmentPayload($entertainment->load('plan:id,name,level'))], 201);
    }

    public function showEntertainment(Request $request, Entertainment $entertainment): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.view'), 403);

        return response()->json(['data' => $this->entertainmentPayload($entertainment->load('plan:id,name,level')) + [
            'genre_ids' => DB::table('entertainment_gener_mapping')->where('entertainment_id', $entertainment->getKey())->whereNull('deleted_at')->orderBy('genre_id')->pluck('genre_id')->all(),
            'talent_ids' => DB::table('entertainment_talent_mapping')->where('entertainment_id', $entertainment->getKey())->whereNull('deleted_at')->orderBy('talent_id')->pluck('talent_id')->all(),
            'genres' => DB::table('entertainment_gener_mapping as mapping')->join('genres', 'genres.id', '=', 'mapping.genre_id')
                ->where('mapping.entertainment_id', $entertainment->getKey())->whereNull('mapping.deleted_at')->whereNull('genres.deleted_at')
                ->orderBy('genres.name')->get(['genres.id', 'genres.name', 'genres.name_bn', 'genres.status']),
            'talents' => DB::table('entertainment_talent_mapping as mapping')->join('cast_crew', 'cast_crew.id', '=', 'mapping.talent_id')
                ->where('mapping.entertainment_id', $entertainment->getKey())->whereNull('mapping.deleted_at')->whereNull('cast_crew.deleted_at')
                ->orderBy('cast_crew.name')->get(['cast_crew.id', 'cast_crew.name', 'cast_crew.type', 'cast_crew.status']),
        ]]);
    }

    public function updateEntertainment(Request $request, Entertainment $entertainment, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.update'), 403);
        abort_if((bool) $entertainment->status, 409, 'Published content must be changed through a reviewed content revision.');

        $data = $this->validatedEntertainmentData($request, true);
        $this->support->authorizeMediaAssetAssignment($request, $data);
        $genreIds = $data['genre_ids'] ?? null;
        $talentIds = $data['talent_ids'] ?? null;
        unset($data['genre_ids'], $data['talent_ids']);
        $this->support->validateAccessRequirements(
            $data['movie_access'] ?? $entertainment->movie_access ?? 'free',
            $data['plan_id'] ?? $entertainment->plan_id,
            $data['price'] ?? $entertainment->price,
            $data['purchase_type'] ?? $entertainment->purchase_type,
            $data['available_for'] ?? $entertainment->available_for,
            $data['access_duration'] ?? $entertainment->access_duration,
        );

        DB::transaction(function () use ($request, $entertainment, $data, $genreIds, $talentIds, $audit): void {
            $locked = Entertainment::query()->whereKey($entertainment->getKey())->lockForUpdate()->firstOrFail();
            if (array_key_exists('media_asset_id', $data)) {
                $this->support->assertReadyMediaAsset($data['media_asset_id']);
            }
            abort_if((bool) $locked->status, 409, 'This content was published while you were editing it.');
            $this->support->abortIfReviewLocked('entertainment', (string) $locked->getKey());

            $before = $this->entertainmentAuditSummary($locked);
            $locked->forceFill($data + ['updated_by' => $request->user()->getKey()])->save();
            if ($genreIds !== null || $talentIds !== null) {
                $this->syncEntertainmentAssignments(
                    $locked,
                    $genreIds ?? DB::table('entertainment_gener_mapping')->where('entertainment_id', $locked->getKey())->whereNull('deleted_at')->pluck('genre_id')->all(),
                    $talentIds ?? DB::table('entertainment_talent_mapping')->where('entertainment_id', $locked->getKey())->whereNull('deleted_at')->pluck('talent_id')->all(),
                    (int) $request->user()->getKey(),
                );
            }

            $audit->record(
                $request->user(),
                'entertainment.draft.updated',
                Entertainment::class,
                $locked->getKey(),
                $before,
                $this->entertainmentAuditSummary($locked),
            );
        });

        return response()->json(['data' => $this->entertainmentPayload($entertainment->fresh()->load('plan:id,name,level'))]);
    }

    public function destroyEntertainment(Request $request, Entertainment $entertainment, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.delete'), 403);

        DB::transaction(function () use ($request, $entertainment, $audit): void {
            $locked = Entertainment::query()->whereKey($entertainment->getKey())->lockForUpdate()->firstOrFail();
            abort_if((bool) $locked->status, 409, 'Published content cannot be deleted from the draft catalog.');
            $this->support->abortIfReviewLocked('entertainment', (string) $locked->getKey());

            $before = $this->entertainmentAuditSummary($locked);
            $locked->delete();

            $audit->record(
                $request->user(),
                'entertainment.draft.deleted',
                Entertainment::class,
                $locked->getKey(),
                $before,
                ['deleted' => true],
            );
        });

        return response()->json(['data' => ['deleted' => true]]);
    }

    // -------------------------------------------------------------------------
    // Bulk Import
    // -------------------------------------------------------------------------

    public function bulkImport(Request $request, AdminAuditLogger $audit, CatalogImportPreflightService $preflight): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.create'), 403);

        $data = $request->validate([
            'entity_type' => ['required', 'string', Rule::in(['movies', 'tvshows', 'seasons', 'episodes', 'videos', 'cast_crew', 'genres'])],
            'file' => ['required', 'file', 'mimes:csv,xlsx,xls', 'max:10240'],
            'cast_crew_type' => ['sometimes', 'string', Rule::in(['actor', 'director'])],
        ]);

        // Jobs resolve storage_path('app/'.$filePath), which corresponds to the 'local' disk root.
        $path = $request->file('file')->store('imports', 'local');
        abort_if(! $path, 500, 'The import file could not be stored.');

        $validation = $preflight->validate($data['entity_type'], $path);
        if (! $validation['valid']) {
            Storage::disk('local')->delete($path);

            return response()->json([
                'message' => $validation['message'],
                'errors' => ['file' => $validation['errors'] ?: [$validation['message']]],
                'data' => [
                    'entity_type' => $data['entity_type'],
                    'status' => 'validation_failed',
                    'errors' => $validation['errors'],
                    'invalid_rows' => $validation['invalid_rows'],
                ],
            ], 422);
        }

        $userId = $request->user()->getKey();
        $runId = (string) Str::uuid7();
        DB::table('catalog_import_runs')->insert([
            'id' => $runId,
            'requested_by' => $userId,
            'entity_type' => $data['entity_type'],
            'cast_crew_type' => $data['entity_type'] === 'cast_crew' ? ($data['cast_crew_type'] ?? 'actor') : null,
            'source_filename' => mb_substr($request->file('file')->getClientOriginalName(), 0, 255),
            'file_path' => $path,
            'status' => 'queued',
            'queued_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            RunCatalogImportJob::dispatch($runId);
        } catch (\Throwable $exception) {
            DB::table('catalog_import_runs')->where('id', $runId)->where('status', 'queued')->update([
                'status' => 'dispatch_unknown', 'error_code' => 'queue_delivery_uncertain', 'updated_at' => now(),
            ]);
            Log::error('Catalog import queue delivery is uncertain.', ['run_id' => $runId, 'exception' => $exception::class]);
        }
        $dispatchStatus = DB::table('catalog_import_runs')->where('id', $runId)->value('status') ?? 'queued';

        $audit->record(
            $request->user(),
            'catalog.bulk_import.dispatched',
            'catalog_import',
            $runId,
            null,
            ['entity_type' => $data['entity_type'], 'source_filename' => mb_substr($request->file('file')->getClientOriginalName(), 0, 255), 'status' => $dispatchStatus],
        );

        return response()->json([
            'data' => [
                'entity_type' => $data['entity_type'],
                'id' => $runId,
                'file_name' => mb_substr($request->file('file')->getClientOriginalName(), 0, 255),
                'file_path' => $path,
                'status' => $dispatchStatus,
                'validation' => [
                    'status' => 'sample_passed',
                    'scope' => 'full_file',
                    'message' => $validation['message'],
                    'errors' => [],
                    'invalid_rows' => 0,
                ],
            ],
        ], 202);
    }

    // -------------------------------------------------------------------------
    // Validation & Helpers
    // -------------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function validatedEntertainmentData(Request $request, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'name' => [$required, 'string', 'max:255'],
            'name_bn' => ['sometimes', 'nullable', 'string', 'max:255'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:255'],
            'type' => [$required, 'string', Rule::in(['movie', 'tvshow'])],
            'description' => ['sometimes', 'nullable', 'string', 'max:30000'],
            'description_bn' => ['sometimes', 'nullable', 'string', 'max:30000'],
            'short_description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'poster_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'poster_tv_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'thumbnail_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'media_asset_id' => ['sometimes', 'nullable', 'integer', Rule::exists('media_assets', 'id')->where('status', 'ready')->whereIn('category', ['movie', 'episode', 'video', 'standalone_video'])->whereNull('deleted_at')],
            'genre_ids' => ['sometimes', 'array', 'max:50'],
            'genre_ids.*' => ['required', 'string', 'distinct', Rule::exists('genres', 'id')->whereNull('deleted_at')],
            'talent_ids' => ['sometimes', 'array', 'max:100'],
            'talent_ids.*' => ['required', 'string', 'distinct', Rule::exists('cast_crew', 'id')->whereNull('deleted_at')],
            'trailer_url_type' => ['sometimes', 'nullable', 'string', 'max:64'],
            'trailer_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'duration' => ['sometimes', 'nullable', 'string', 'max:32'],
            'release_date' => ['sometimes', 'nullable', 'date'],
            'language' => ['sometimes', 'nullable', 'string', 'max:64'],
            'movie_access' => [$partial ? 'sometimes' : 'required', 'string', Rule::in(['free', 'paid', 'pay-per-view'])],
            'plan_id' => ['sometimes', 'nullable', 'integer', Rule::exists('plan', 'id')->where('status', 1)],
            'IMDb_rating' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:10'],
            'content_rating' => ['sometimes', 'nullable', 'string', 'max:100'],
            'is_restricted' => ['sometimes', 'boolean'],
            'enable_subtitle' => ['sometimes', 'boolean'],
            'enable_clips' => ['sometimes', 'boolean'],
            'price' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'purchase_type' => ['sometimes', 'nullable', 'string', Rule::in(['rental', 'onetime'])],
            'access_duration' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:3650'],
            'discount' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99'],
            'available_for' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:3650'],
        ]);
    }

    /** @param array<int, string> $genreIds @param array<int, string> $talentIds */
    private function syncEntertainmentAssignments(Entertainment $item, array $genreIds, array $talentIds, int $actorId): void
    {
        DB::table('entertainment_gener_mapping')->where('entertainment_id', $item->getKey())->delete();
        DB::table('entertainment_talent_mapping')->where('entertainment_id', $item->getKey())->delete();
        $now = now();
        if ($genreIds !== []) {
            DB::table('entertainment_gener_mapping')->insert(array_map(static fn (string $genreId): array => [
                'entertainment_id' => $item->getKey(), 'genre_id' => $genreId, 'created_by' => $actorId,
                'updated_by' => $actorId, 'created_at' => $now, 'updated_at' => $now,
            ], $genreIds));
        }
        if ($talentIds !== []) {
            DB::table('entertainment_talent_mapping')->insert(array_map(static fn (string $talentId): array => [
                'entertainment_id' => $item->getKey(), 'talent_id' => $talentId, 'created_by' => $actorId,
                'updated_by' => $actorId, 'created_at' => $now, 'updated_at' => $now,
            ], $talentIds));
        }
    }

    /** @return array<string, mixed> */
    private function entertainmentPayload(Entertainment $item): array
    {
        return [
            'id' => (string) $item->getKey(),
            'name' => $item->getRawOriginal('name'),
            'name_bn' => $item->getRawOriginal('name_bn'),
            'slug' => $item->getAttribute('slug'),
            'type' => $item->type,
            'description' => $item->getRawOriginal('description'),
            'description_bn' => $item->getRawOriginal('description_bn'),
            'short_description' => $item->short_description,
            'poster_url' => $item->poster_url,
            'poster_tv_url' => $item->poster_tv_url,
            'thumbnail_url' => $item->thumbnail_url,
            'trailer_url_type' => $item->trailer_url_type,
            'trailer_url' => $item->trailer_url,
            'duration' => $item->duration,
            'release_date' => $item->release_date?->toDateString(),
            'language' => $item->language,
            'movie_access' => $item->movie_access ?: 'free',
            'plan_id' => $item->plan_id,
            'plan' => $item->plan?->only(['id', 'name', 'level']),
            'IMDb_rating' => $item->IMDb_rating,
            'content_rating' => $item->content_rating,
            'is_restricted' => (bool) $item->is_restricted,
            'enable_subtitle' => (bool) $item->enable_subtitle,
            'enable_clips' => (bool) $item->enable_clips,
            'price' => $item->price,
            'purchase_type' => $item->purchase_type,
            'access_duration' => $item->access_duration,
            'discount' => $item->discount,
            'available_for' => $item->available_for,
            'status' => (bool) $item->status ? 'published' : 'draft',
            'media_asset_id' => $item->media_asset_id,
            'updated_at' => $item->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function entertainmentAuditSummary(Entertainment $item): array
    {
        return $item->only(['name', 'type', 'movie_access', 'plan_id', 'release_date', 'status', 'media_asset_id']) + [
            'genre_ids' => DB::table('entertainment_gener_mapping')->where('entertainment_id', $item->getKey())->whereNull('deleted_at')->orderBy('genre_id')->pluck('genre_id')->all(),
            'talent_ids' => DB::table('entertainment_talent_mapping')->where('entertainment_id', $item->getKey())->whereNull('deleted_at')->orderBy('talent_id')->pluck('talent_id')->all(),
        ];
    }

}
