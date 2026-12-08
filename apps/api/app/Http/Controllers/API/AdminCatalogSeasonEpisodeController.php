<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Content\AdminCatalogSupport;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Episode\Models\Episode;
use Modules\Season\Models\Season;

class AdminCatalogSeasonEpisodeController extends Controller
{
    public function __construct(
        private readonly AdminCatalogSupport $support,
    ) {}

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
            $term = $this->support->likeTerm($filters['search']);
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
            'meta' => $this->support->paginationMeta($items),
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
            $term = $this->support->likeTerm($filters['search']);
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
        $reviewStatuses = $this->support->latestReviewStatuses('episode', $items->getCollection()->map(fn (Episode $e): string => (string) $e->getKey()));

        return response()->json([
            'data' => $items->getCollection()->map(fn (Episode $episode): array => $this->episodePayload($episode) + [
                'review_status' => $reviewStatuses->get((string) $episode->getKey())?->status,
            ])->values(),
            'meta' => $this->support->paginationMeta($items),
        ]);
    }

    public function storeEpisode(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.create'), 403);

        $data = $this->validatedEpisodeData($request);
        $this->support->authorizeMediaAssetAssignment($request, $data);
        $this->support->validateAccessRequirements(
            $data['access'] ?? 'free',
            $data['plan_id'] ?? null,
            $data['price'] ?? null,
            $data['purchase_type'] ?? null,
            $data['available_for'] ?? null,
            $data['access_duration'] ?? null,
        );

        $episode = DB::transaction(function () use ($request, $data, $audit): Episode {
            $this->support->assertReadyMediaAsset($data['media_asset_id'] ?? null);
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
        $this->support->authorizeMediaAssetAssignment($request, $data);
        $this->support->validateAccessRequirements(
            $data['access'] ?? $episode->access ?? 'free',
            $data['plan_id'] ?? $episode->plan_id,
            $data['price'] ?? $episode->price,
            $data['purchase_type'] ?? $episode->purchase_type,
            $data['available_for'] ?? $episode->available_for,
            $data['access_duration'] ?? $episode->access_duration,
        );

        DB::transaction(function () use ($request, $episode, $data, $audit): void {
            $locked = Episode::query()->whereKey($episode->getKey())->lockForUpdate()->firstOrFail();
            if (array_key_exists('media_asset_id', $data)) {
                $this->support->assertReadyMediaAsset($data['media_asset_id']);
            }
            abort_if((bool) $locked->status, 409, 'This episode was published while you were editing it.');
            $this->support->abortIfReviewLocked('episode', (string) $locked->getKey());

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
            $this->support->abortIfReviewLocked('episode', (string) $locked->getKey());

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
    private function episodeAuditSummary(Episode $episode): array
    {
        return $episode->only(['name', 'entertainment_id', 'season_id', 'episode_number', 'access', 'plan_id', 'release_date', 'status', 'media_asset_id']);
    }
}
