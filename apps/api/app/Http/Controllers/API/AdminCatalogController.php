<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Jobs\RunCatalogImportJob;
use App\Models\AdminContentReviewSubmission;
use App\Services\Content\CatalogImportPreflightService;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\CastCrew\Models\CastCrew;
use Modules\Entertainment\Models\Entertainment;
use Modules\Episode\Models\Episode;
use Modules\Genres\Models\Genres;
use Modules\Season\Models\Season;

class AdminCatalogController extends Controller
{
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
            $term = $this->likeTerm($filters['search']);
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
        $reviewStatuses = $this->latestReviewStatuses('entertainment', $items->getCollection()->map(fn (Entertainment $e): string => (string) $e->getKey()));

        return response()->json([
            'data' => $items->getCollection()->map(fn (Entertainment $item): array => $this->entertainmentPayload($item) + [
                'review_status' => $reviewStatuses->get((string) $item->getKey())?->status,
            ])->values(),
            'meta' => $this->paginationMeta($items),
        ]);
    }

    public function storeEntertainment(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.create'), 403);

        $data = $this->validatedEntertainmentData($request);
        $this->authorizeMediaAssetAssignment($request, $data);
        $genreIds = $data['genre_ids'] ?? [];
        $talentIds = $data['talent_ids'] ?? [];
        unset($data['genre_ids'], $data['talent_ids']);
        $this->validateAccessRequirements(
            $data['movie_access'] ?? 'free',
            $data['plan_id'] ?? null,
            $data['price'] ?? null,
            $data['purchase_type'] ?? null,
            $data['available_for'] ?? null,
            $data['access_duration'] ?? null,
        );

        $entertainment = DB::transaction(function () use ($request, $data, $genreIds, $talentIds, $audit): Entertainment {
            $this->assertReadyMediaAsset($data['media_asset_id'] ?? null);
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
        $this->authorizeMediaAssetAssignment($request, $data);
        $genreIds = $data['genre_ids'] ?? null;
        $talentIds = $data['talent_ids'] ?? null;
        unset($data['genre_ids'], $data['talent_ids']);
        $this->validateAccessRequirements(
            $data['movie_access'] ?? $entertainment->movie_access ?? 'free',
            $data['plan_id'] ?? $entertainment->plan_id,
            $data['price'] ?? $entertainment->price,
            $data['purchase_type'] ?? $entertainment->purchase_type,
            $data['available_for'] ?? $entertainment->available_for,
            $data['access_duration'] ?? $entertainment->access_duration,
        );

        DB::transaction(function () use ($request, $entertainment, $data, $genreIds, $talentIds, $audit): void {
            $locked = Entertainment::query()->whereKey($entertainment->getKey())->lockForUpdate()->firstOrFail();
            if (array_key_exists('media_asset_id', $data)) $this->assertReadyMediaAsset($data['media_asset_id']);
            abort_if((bool) $locked->status, 409, 'This content was published while you were editing it.');
            $this->abortIfReviewLocked('entertainment', (string) $locked->getKey());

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
            $this->abortIfReviewLocked('entertainment', (string) $locked->getKey());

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
    // Seasons
    // -------------------------------------------------------------------------

    public function seasons(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.view'), 403);

        $filters = $request->validate([
            'entertainment_id' => ['sometimes', 'string', 'max:64'],
            'search' => ['sometimes', 'string', 'max:120'],
            'status' => ['sometimes', 'string', Rule::in(['draft', 'published'])],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Season::query()->with('entertainmentdata:id,name,type');

        if (! empty($filters['entertainment_id'])) {
            $query->where('entertainment_id', $filters['entertainment_id']);
        }
        if (! empty($filters['search'])) {
            $term = $this->likeTerm($filters['search']);
            $query->where(fn (Builder $builder) => $builder
                ->where('name', 'like', $term)
                ->orWhere('slug', 'like', $term));
        }
        if (isset($filters['status'])) {
            $query->where('status', $filters['status'] === 'published');
        }

        $query->orderBy('season_number')->orderByDesc('updated_at')->orderBy('seasons.id');

        $items = $query->paginate($filters['per_page'] ?? 25)->withQueryString();

        return response()->json([
            'data' => $items->getCollection()->map(fn (Season $season): array => $this->seasonPayload($season))->values(),
            'meta' => $this->paginationMeta($items),
        ]);
    }

    public function storeSeason(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.create'), 403);

        $data = $this->validatedSeasonData($request);

        $season = DB::transaction(function () use ($request, $data, $audit): Season {
            $season = new Season();
            $season->forceFill($data + [
                'status' => $data['status'] ?? false,
                'created_by' => $request->user()->getKey(),
                'updated_by' => $request->user()->getKey(),
            ]);
            $season->save();

            $audit->record(
                $request->user(),
                'season.created',
                Season::class,
                $season->getKey(),
                null,
                $season->only(['name', 'entertainment_id', 'season_number', 'status']),
            );

            return $season;
        });

        return response()->json(['data' => $this->seasonPayload($season->load('entertainmentdata:id,name,type'))], 201);
    }

    public function updateSeason(Request $request, Season $season, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.update'), 403);

        $data = $this->validatedSeasonData($request, true);

        DB::transaction(function () use ($request, $season, $data, $audit): void {
            $locked = Season::query()->whereKey($season->getKey())->lockForUpdate()->firstOrFail();
            $before = $locked->only(['name', 'entertainment_id', 'season_number', 'status']);
            $locked->forceFill($data + ['updated_by' => $request->user()->getKey()])->save();

            $audit->record(
                $request->user(),
                'season.updated',
                Season::class,
                $locked->getKey(),
                $before,
                $locked->only(['name', 'entertainment_id', 'season_number', 'status']),
            );
        });

        return response()->json(['data' => $this->seasonPayload($season->fresh()->load('entertainmentdata:id,name,type'))]);
    }

    public function destroySeason(Request $request, Season $season, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.delete'), 403);

        DB::transaction(function () use ($request, $season, $audit): void {
            $locked = Season::query()->whereKey($season->getKey())->lockForUpdate()->firstOrFail();
            $before = $locked->only(['name', 'entertainment_id', 'season_number', 'status']);
            $locked->delete();

            $audit->record(
                $request->user(),
                'season.deleted',
                Season::class,
                $locked->getKey(),
                $before,
                ['deleted' => true],
            );
        });

        return response()->json(['data' => ['deleted' => true]]);
    }

    // -------------------------------------------------------------------------
    // Episodes
    // -------------------------------------------------------------------------

    public function episodes(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.view'), 403);

        $filters = $request->validate([
            'entertainment_id' => ['sometimes', 'string', 'max:64'],
            'season_id' => ['sometimes', 'string', 'max:64'],
            'search' => ['sometimes', 'string', 'max:120'],
            'status' => ['sometimes', 'string', Rule::in(['draft', 'published'])],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Episode::query()->with(['seasondata:id,name,season_number', 'plan:id,name,level']);

        if (! empty($filters['entertainment_id'])) {
            $query->where('entertainment_id', $filters['entertainment_id']);
        }
        if (! empty($filters['season_id'])) {
            $query->where('season_id', $filters['season_id']);
        }
        if (! empty($filters['search'])) {
            $term = $this->likeTerm($filters['search']);
            $query->where(fn (Builder $builder) => $builder
                ->where('name', 'like', $term)
                ->orWhere('name_bn', 'like', $term)
                ->orWhere('slug', 'like', $term));
        }
        if (isset($filters['status'])) {
            $query->where('status', $filters['status'] === 'published');
        }

        $query->orderBy('episode_number')->orderByDesc('updated_at')->orderBy('episodes.id');

        $items = $query->paginate($filters['per_page'] ?? 25)->withQueryString();
        $reviewStatuses = $this->latestReviewStatuses('episode', $items->getCollection()->map(fn (Episode $e): string => (string) $e->getKey()));

        return response()->json([
            'data' => $items->getCollection()->map(fn (Episode $episode): array => $this->episodePayload($episode) + [
                'review_status' => $reviewStatuses->get((string) $episode->getKey())?->status,
            ])->values(),
            'meta' => $this->paginationMeta($items),
        ]);
    }

    public function storeEpisode(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.create'), 403);

        $data = $this->validatedEpisodeData($request);
        $this->authorizeMediaAssetAssignment($request, $data);
        $this->validateAccessRequirements(
            $data['access'] ?? 'free',
            $data['plan_id'] ?? null,
            $data['price'] ?? null,
            $data['purchase_type'] ?? null,
            $data['available_for'] ?? null,
            $data['access_duration'] ?? null,
        );

        $episode = DB::transaction(function () use ($request, $data, $audit): Episode {
            $this->assertReadyMediaAsset($data['media_asset_id'] ?? null);
            $episode = new Episode();
            $episode->forceFill($data + [
                'status' => false,
                'created_by' => $request->user()->getKey(),
                'updated_by' => $request->user()->getKey(),
            ]);
            $episode->save();

            $audit->record(
                $request->user(),
                'episode.draft.created',
                Episode::class,
                $episode->getKey(),
                null,
                $this->episodeAuditSummary($episode),
            );

            return $episode;
        });

        return response()->json(['data' => $this->episodePayload($episode->load(['seasondata:id,name,season_number', 'plan:id,name,level']))], 201);
    }

    public function updateEpisode(Request $request, Episode $episode, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.update'), 403);
        abort_if((bool) $episode->status, 409, 'Published episodes must be changed through a reviewed content revision.');

        $data = $this->validatedEpisodeData($request, true);
        $this->authorizeMediaAssetAssignment($request, $data);
        $this->validateAccessRequirements(
            $data['access'] ?? $episode->access ?? 'free',
            $data['plan_id'] ?? $episode->plan_id,
            $data['price'] ?? $episode->price,
            $data['purchase_type'] ?? $episode->purchase_type,
            $data['available_for'] ?? $episode->available_for,
            $data['access_duration'] ?? $episode->access_duration,
        );

        DB::transaction(function () use ($request, $episode, $data, $audit): void {
            $locked = Episode::query()->whereKey($episode->getKey())->lockForUpdate()->firstOrFail();
            if (array_key_exists('media_asset_id', $data)) $this->assertReadyMediaAsset($data['media_asset_id']);
            abort_if((bool) $locked->status, 409, 'This episode was published while you were editing it.');
            $this->abortIfReviewLocked('episode', (string) $locked->getKey());

            $before = $this->episodeAuditSummary($locked);
            $locked->forceFill($data + ['updated_by' => $request->user()->getKey()])->save();

            $audit->record(
                $request->user(),
                'episode.draft.updated',
                Episode::class,
                $locked->getKey(),
                $before,
                $this->episodeAuditSummary($locked),
            );
        });

        return response()->json(['data' => $this->episodePayload($episode->fresh()->load(['seasondata:id,name,season_number', 'plan:id,name,level']))]);
    }

    public function destroyEpisode(Request $request, Episode $episode, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.delete'), 403);

        DB::transaction(function () use ($request, $episode, $audit): void {
            $locked = Episode::query()->whereKey($episode->getKey())->lockForUpdate()->firstOrFail();
            abort_if((bool) $locked->status, 409, 'Published episodes cannot be deleted from the draft catalog.');
            $this->abortIfReviewLocked('episode', (string) $locked->getKey());

            $before = $this->episodeAuditSummary($locked);
            $locked->delete();

            $audit->record(
                $request->user(),
                'episode.draft.deleted',
                Episode::class,
                $locked->getKey(),
                $before,
                ['deleted' => true],
            );
        });

        return response()->json(['data' => ['deleted' => true, 'retained_media_asset_id' => $episode->media_asset_id]]);
    }

    // -------------------------------------------------------------------------
    // Genres
    // -------------------------------------------------------------------------

    public function genres(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.view'), 403);

        $filters = $request->validate([
            'search' => ['sometimes', 'string', 'max:120'],
            'status' => ['sometimes', 'boolean'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Genres::query();

        if (! empty($filters['search'])) {
            $term = $this->likeTerm($filters['search']);
            $query->where(fn (Builder $builder) => $builder
                ->where('name', 'like', $term)
                ->orWhere('name_bn', 'like', $term)
                ->orWhere('slug', 'like', $term));
        }
        if (array_key_exists('status', $filters)) {
            $query->where('status', (bool) $filters['status']);
        }

        $query->orderBy('name')->orderBy('genres.id');

        $items = $query->paginate($filters['per_page'] ?? 25)->withQueryString();

        return response()->json([
            'data' => $items->getCollection()->map(fn (Genres $genre): array => $this->genrePayload($genre))->values(),
            'meta' => $this->paginationMeta($items),
        ]);
    }

    public function storeGenre(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.create'), 403);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'name_bn' => ['sometimes', 'nullable', 'string', 'max:255'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:255'],
            'file_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'description' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'description_bn' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'status' => ['sometimes', 'boolean'],
        ]);

        $genre = DB::transaction(function () use ($request, $data, $audit): Genres {
            $genre = new Genres();
            $genre->forceFill($data + [
                'slug' => $data['slug'] ?? Str::slug(trim($data['name'])),
                'status' => $data['status'] ?? true,
                'created_by' => $request->user()->getKey(),
                'updated_by' => $request->user()->getKey(),
            ]);
            $genre->save();

            $audit->record(
                $request->user(),
                'genre.created',
                Genres::class,
                $genre->getKey(),
                null,
                $genre->only(['name', 'slug', 'status']),
            );

            return $genre;
        });

        return response()->json(['data' => $this->genrePayload($genre)], 201);
    }

    public function updateGenre(Request $request, Genres $genre, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.update'), 403);

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'name_bn' => ['sometimes', 'nullable', 'string', 'max:255'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:255'],
            'file_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'description' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'description_bn' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'status' => ['sometimes', 'boolean'],
        ]);

        DB::transaction(function () use ($request, $genre, $data, $audit): void {
            $locked = Genres::query()->whereKey($genre->getKey())->lockForUpdate()->firstOrFail();
            $before = $locked->only(['name', 'slug', 'status']);
            $locked->forceFill($data + ['updated_by' => $request->user()->getKey()])->save();

            $audit->record(
                $request->user(),
                'genre.updated',
                Genres::class,
                $locked->getKey(),
                $before,
                $locked->only(['name', 'slug', 'status']),
            );
        });

        return response()->json(['data' => $this->genrePayload($genre->fresh())]);
    }

    public function destroyGenre(Request $request, Genres $genre, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.delete'), 403);

        DB::transaction(function () use ($request, $genre, $audit): void {
            $locked = Genres::query()->whereKey($genre->getKey())->lockForUpdate()->firstOrFail();
            $before = $locked->only(['name', 'slug', 'status']);
            $locked->delete();

            $audit->record(
                $request->user(),
                'genre.deleted',
                Genres::class,
                $locked->getKey(),
                $before,
                ['deleted' => true],
            );
        });

        return response()->json(['data' => ['deleted' => true]]);
    }

    // -------------------------------------------------------------------------
    // Cast & Crew
    // -------------------------------------------------------------------------

    public function castCrew(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.view'), 403);

        $filters = $request->validate([
            'search' => ['sometimes', 'string', 'max:120'],
            'type' => ['sometimes', 'string', Rule::in(['actor', 'director'])],
            'status' => ['sometimes', 'boolean'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = CastCrew::query();

        if (! empty($filters['search'])) {
            $term = $this->likeTerm($filters['search']);
            $query->where('name', 'like', $term);
        }
        if (isset($filters['type'])) {
            $query->where('type', $filters['type']);
        }
        if (array_key_exists('status', $filters)) {
            $query->where('status', (bool) $filters['status']);
        }

        $query->orderBy('name')->orderBy('cast_crew.id');

        $items = $query->paginate($filters['per_page'] ?? 25)->withQueryString();

        return response()->json([
            'data' => $items->getCollection()->map(fn (CastCrew $member): array => $this->castCrewPayload($member))->values(),
            'meta' => $this->paginationMeta($items),
        ]);
    }

    public function storeCastCrew(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.create'), 403);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', 'string', Rule::in(['actor', 'director'])],
            'file_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'tmdb_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'bio' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'place_of_birth' => ['sometimes', 'nullable', 'string', 'max:255'],
            'dob' => ['sometimes', 'nullable', 'date'],
            'designation' => ['sometimes', 'nullable', 'string', 'max:255'],
            'status' => ['sometimes', 'boolean'],
        ]);

        $member = DB::transaction(function () use ($request, $data, $audit): CastCrew {
            $member = new CastCrew();
            $member->forceFill($data + [
                'status' => $data['status'] ?? true,
                'created_by' => $request->user()->getKey(),
                'updated_by' => $request->user()->getKey(),
            ]);
            $member->save();

            $audit->record(
                $request->user(),
                'cast_crew.created',
                CastCrew::class,
                $member->getKey(),
                null,
                $member->only(['name', 'type', 'status']),
            );

            return $member;
        });

        return response()->json(['data' => $this->castCrewPayload($member)], 201);
    }

    public function updateCastCrew(Request $request, CastCrew $castCrew, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.update'), 403);

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'type' => ['sometimes', 'string', Rule::in(['actor', 'director'])],
            'file_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'tmdb_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'bio' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'place_of_birth' => ['sometimes', 'nullable', 'string', 'max:255'],
            'dob' => ['sometimes', 'nullable', 'date'],
            'designation' => ['sometimes', 'nullable', 'string', 'max:255'],
            'status' => ['sometimes', 'boolean'],
        ]);

        DB::transaction(function () use ($request, $castCrew, $data, $audit): void {
            $locked = CastCrew::query()->whereKey($castCrew->getKey())->lockForUpdate()->firstOrFail();
            $before = $locked->only(['name', 'type', 'status']);
            $locked->forceFill($data + ['updated_by' => $request->user()->getKey()])->save();

            $audit->record(
                $request->user(),
                'cast_crew.updated',
                CastCrew::class,
                $locked->getKey(),
                $before,
                $locked->only(['name', 'type', 'status']),
            );
        });

        return response()->json(['data' => $this->castCrewPayload($castCrew->fresh())]);
    }

    public function destroyCastCrew(Request $request, CastCrew $castCrew, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.delete'), 403);

        DB::transaction(function () use ($request, $castCrew, $audit): void {
            $locked = CastCrew::query()->whereKey($castCrew->getKey())->lockForUpdate()->firstOrFail();
            $before = $locked->only(['name', 'type', 'status']);
            $locked->delete();

            $audit->record(
                $request->user(),
                'cast_crew.deleted',
                CastCrew::class,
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

    /** @return array<string, mixed> */
    private function validatedSeasonData(Request $request, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'name' => [$required, 'string', 'max:255'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:255'],
            'entertainment_id' => [$required, 'string', Rule::exists('entertainments', 'id')],
            'season_number' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'season_index' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'poster_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'poster_tv_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'short_desc' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'description' => ['sometimes', 'nullable', 'string', 'max:30000'],
            'trailer_url_type' => ['sometimes', 'nullable', 'string', 'max:64'],
            'trailer_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'status' => ['sometimes', 'boolean'],
        ]);
    }

    /** @return array<string, mixed> */
    private function validatedEpisodeData(Request $request, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'name' => [$required, 'string', 'max:255'],
            'name_bn' => ['sometimes', 'nullable', 'string', 'max:255'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:255'],
            'entertainment_id' => [$required, 'string', Rule::exists('entertainments', 'id')],
            'season_id' => [$required, 'string', Rule::exists('seasons', 'id')],
            'episode_number' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'description' => ['sometimes', 'nullable', 'string', 'max:30000'],
            'description_bn' => ['sometimes', 'nullable', 'string', 'max:30000'],
            'short_desc' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'poster_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'media_asset_id' => ['sometimes', 'nullable', 'integer', Rule::exists('media_assets', 'id')->where('status', 'ready')->whereIn('category', ['movie', 'episode', 'video', 'standalone_video'])->whereNull('deleted_at')],
            'poster_tv_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'trailer_url_type' => ['sometimes', 'nullable', 'string', 'max:64'],
            'trailer_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'duration' => ['sometimes', 'nullable', 'string', 'max:32'],
            'release_date' => ['sometimes', 'nullable', 'date'],
            'access' => [$partial ? 'sometimes' : 'required', 'string', Rule::in(['free', 'paid', 'pay-per-view'])],
            'plan_id' => ['sometimes', 'nullable', 'integer', Rule::exists('plan', 'id')->where('status', 1)],
            'IMDb_rating' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:10'],
            'content_rating' => ['sometimes', 'nullable', 'string', 'max:100'],
            'is_restricted' => ['sometimes', 'boolean'],
            'enable_subtitle' => ['sometimes', 'boolean'],
            'price' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'purchase_type' => ['sometimes', 'nullable', 'string', Rule::in(['rental', 'onetime'])],
            'access_duration' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:3650'],
            'discount' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99'],
            'available_for' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:3650'],
        ]);
    }

    private function validateAccessRequirements(
        string $access,
        mixed $planId,
        mixed $price,
        mixed $purchaseType,
        mixed $availableFor,
        mixed $accessDuration,
    ): void {
        if ($access === 'paid') {
            abort_unless(! empty($planId), 422, 'Choose an active subscription plan for paid access.');
        }
        if ($access === 'pay-per-view') {
            abort_unless(
                is_numeric($price)
                    && in_array($purchaseType, ['rental', 'onetime'], true)
                    && (int) $availableFor > 0
                    && ($purchaseType !== 'rental' || (int) $accessDuration > 0),
                422,
                'Pay-per-view content needs a price, purchase type, availability window, and rental duration when applicable.',
            );
        }
    }

    /** @param array<string, mixed> $data */
    private function authorizeMediaAssetAssignment(Request $request, array $data): void
    {
        if (array_key_exists('media_asset_id', $data)) {
            abort_unless(ExplicitPermission::allows($request->user(), 'media.update'), 403,
                'Media update permission is required to attach a source asset to catalog content.');
        }
    }

    private function assertReadyMediaAsset(mixed $assetId): void
    {
        if ($assetId === null) return;
        $asset = DB::table('media_assets')->where('id', $assetId)->where('status', 'ready')
            ->whereIn('category', ['movie', 'episode', 'video', 'standalone_video'])->whereNull('deleted_at')->lockForUpdate()->first();
        abort_unless($asset, 422, 'Choose a ready media asset that supports this catalog content.');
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

    private function abortIfReviewLocked(string $contentType, string $contentId): void
    {
        $reviewStatus = AdminContentReviewSubmission::query()
            ->where('content_type', $contentType)
            ->where('content_id', $contentId)
            ->latest('revision')
            ->value('status');

        abort_if(
            in_array($reviewStatus, ['in_review', 'approved'], true),
            409,
            'This content is locked while it is awaiting review or publication.',
        );
    }

    /** @return Collection<string, AdminContentReviewSubmission> */
    private function latestReviewStatuses(string $contentType, Collection $contentIds): Collection
    {
        if ($contentIds->isEmpty()) {
            return collect();
        }

        return AdminContentReviewSubmission::query()
            ->where('content_type', $contentType)
            ->whereIn('content_id', $contentIds)
            ->orderByDesc('revision')
            ->get(['content_id', 'status', 'revision'])
            ->unique('content_id')
            ->keyBy('content_id');
    }

    private function likeTerm(string $search): string
    {
        return '%'.addcslashes($search, '%_\\').'%';
    }

    /** @return array<string, int> */
    private function paginationMeta(LengthAwarePaginator $paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ];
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
    private function seasonPayload(Season $season): array
    {
        return [
            'id' => (string) $season->getKey(),
            'name' => $season->name,
            'slug' => $season->slug,
            'entertainment_id' => $season->entertainment_id ? (string) $season->entertainment_id : null,
            'entertainment' => $season->entertainmentdata?->only(['id', 'name', 'type']),
            'season_number' => $season->season_number,
            'season_index' => $season->season_index,
            'poster_url' => $season->poster_url,
            'poster_tv_url' => $season->poster_tv_url,
            'short_desc' => $season->short_desc,
            'description' => $season->description,
            'trailer_url_type' => $season->trailer_url_type,
            'trailer_url' => $season->trailer_url,
            'access' => $season->access ?: 'free',
            'plan_id' => $season->plan_id,
            'status' => (bool) $season->status ? 'published' : 'draft',
            'updated_at' => $season->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function episodePayload(Episode $episode): array
    {
        return [
            'id' => (string) $episode->getKey(),
            'name' => $episode->getRawOriginal('name'),
            'name_bn' => $episode->getRawOriginal('name_bn'),
            'slug' => $episode->slug,
            'entertainment_id' => $episode->entertainment_id ? (string) $episode->entertainment_id : null,
            'season_id' => $episode->season_id ? (string) $episode->season_id : null,
            'season' => $episode->seasondata?->only(['id', 'name', 'season_number']),
            'episode_number' => $episode->episode_number,
            'description' => $episode->getRawOriginal('description'),
            'description_bn' => $episode->getRawOriginal('description_bn'),
            'short_desc' => $episode->short_desc,
            'poster_url' => $episode->poster_url,
            'poster_tv_url' => $episode->poster_tv_url,
            'trailer_url_type' => $episode->trailer_url_type,
            'trailer_url' => $episode->trailer_url,
            'duration' => $episode->duration,
            'release_date' => $episode->release_date?->toDateString(),
            'access' => $episode->access ?: 'free',
            'plan_id' => $episode->plan_id,
            'plan' => $episode->plan?->only(['id', 'name', 'level']),
            'IMDb_rating' => $episode->IMDb_rating,
            'content_rating' => $episode->content_rating,
            'is_restricted' => (bool) $episode->is_restricted,
            'enable_subtitle' => (bool) $episode->enable_subtitle,
            'price' => $episode->price,
            'purchase_type' => $episode->purchase_type,
            'access_duration' => $episode->access_duration,
            'discount' => $episode->discount,
            'available_for' => $episode->available_for,
            'status' => (bool) $episode->status ? 'published' : 'draft',
            'media_asset_id' => $episode->media_asset_id,
            'updated_at' => $episode->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function genrePayload(Genres $genre): array
    {
        return [
            'id' => (string) $genre->getKey(),
            'name' => $genre->getRawOriginal('name'),
            'name_bn' => $genre->getRawOriginal('name_bn'),
            'slug' => $genre->slug,
            'file_url' => $genre->file_url,
            'description' => $genre->getRawOriginal('description'),
            'description_bn' => $genre->getRawOriginal('description_bn'),
            'status' => (bool) $genre->status,
            'updated_at' => $genre->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function castCrewPayload(CastCrew $member): array
    {
        return [
            'id' => (string) $member->getKey(),
            'name' => $member->name,
            'type' => $member->type,
            'file_url' => $member->file_url,
            'tmdb_id' => $member->tmdb_id,
            'bio' => $member->bio,
            'place_of_birth' => $member->place_of_birth,
            'dob' => $member->dob,
            'designation' => $member->designation,
            'status' => (bool) $member->status,
            'updated_at' => $member->updated_at?->toIso8601String(),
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

    /** @return array<string, mixed> */
    private function episodeAuditSummary(Episode $episode): array
    {
        return $episode->only(['name', 'entertainment_id', 'season_id', 'episode_number', 'access', 'plan_id', 'release_date', 'status', 'media_asset_id']);
    }
}
