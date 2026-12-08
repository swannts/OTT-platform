<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\CatalogServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Catalog\ListEpisodesRequest;
use App\Http\Requests\API\Catalog\ListSeasonsRequest;
use App\Http\Requests\API\Catalog\StoreEpisodeRequest;
use App\Http\Requests\API\Catalog\StoreSeasonRequest;
use App\Http\Requests\API\Catalog\UpdateEpisodeRequest;
use App\Http\Requests\API\Catalog\UpdateSeasonRequest;
use App\Http\Resources\API\Catalog\EpisodeResource;
use App\Http\Resources\API\Catalog\SeasonResource;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Episode\Models\Episode;
use Modules\Season\Models\Season;

class AdminCatalogSeasonEpisodeController extends Controller
{
    public function __construct(
        private readonly CatalogServiceInterface $catalog,
    ) {}

    public function seasons(ListSeasonsRequest $request): JsonResponse
    {
        $result = $this->catalog->listSeasons($request->validated());

        return response()->json([
            'data' => SeasonResource::collection($result['items']->getCollection())->resolve($request),
            'meta' => $result['meta'],
        ]);
    }

    public function storeSeason(StoreSeasonRequest $request): JsonResponse
    {
        $season = $this->catalog->createSeason($request->validated(), $request->user());

        return (new SeasonResource($season))->response()->setStatusCode(201);
    }

    public function updateSeason(UpdateSeasonRequest $request, Season $season): SeasonResource
    {
        return new SeasonResource($this->catalog->updateSeason($season, $request->validated(), $request->user()));
    }

    public function destroySeason(Request $request, Season $season): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.delete'), 403);

        $this->catalog->deleteSeason($season, $request->user());

        return response()->json(['data' => ['deleted' => true]]);
    }

    public function episodes(ListEpisodesRequest $request): JsonResponse
    {
        $result = $this->catalog->listEpisodes($request->validated());
        $reviewStatuses = $result['review_statuses'];

        return response()->json([
            'data' => $result['items']->getCollection()->map(
                fn (Episode $episode): EpisodeResource => new EpisodeResource(
                    $episode,
                    $reviewStatuses->get((string) $episode->getKey())?->status,
                    true,
                ),
            )->values(),
            'meta' => $result['meta'],
        ]);
    }

    public function storeEpisode(StoreEpisodeRequest $request): JsonResponse
    {
        $episode = $this->catalog->createEpisode($request->validated(), $request->user());

        return (new EpisodeResource($episode))->response()->setStatusCode(201);
    }

    public function updateEpisode(UpdateEpisodeRequest $request, Episode $episode): EpisodeResource
    {
        return new EpisodeResource($this->catalog->updateEpisode($episode, $request->validated(), $request->user()));
    }

    public function destroyEpisode(Request $request, Episode $episode): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.delete'), 403);

        return response()->json(['data' => $this->catalog->deleteEpisode($episode, $request->user())]);
    }
}
