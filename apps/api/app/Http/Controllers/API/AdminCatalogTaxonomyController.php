<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\CatalogServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Catalog\ListCastCrewRequest;
use App\Http\Requests\API\Catalog\ListGenresRequest;
use App\Http\Requests\API\Catalog\StoreCastCrewRequest;
use App\Http\Requests\API\Catalog\StoreGenreRequest;
use App\Http\Requests\API\Catalog\UpdateCastCrewRequest;
use App\Http\Requests\API\Catalog\UpdateGenreRequest;
use App\Http\Resources\API\Catalog\CastCrewResource;
use App\Http\Resources\API\Catalog\GenreResource;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\CastCrew\Models\CastCrew;
use Modules\Genres\Models\Genres;

class AdminCatalogTaxonomyController extends Controller
{
    public function __construct(
        private readonly CatalogServiceInterface $catalog,
    ) {}

    public function genres(ListGenresRequest $request): JsonResponse
    {
        $result = $this->catalog->listGenres($request->validated());

        return response()->json([
            'data' => GenreResource::collection($result['items']->getCollection())->resolve($request),
            'meta' => $result['meta'],
        ]);
    }

    public function storeGenre(StoreGenreRequest $request): JsonResponse
    {
        $genre = $this->catalog->createGenre($request->validated(), $request->user());

        return (new GenreResource($genre))->response()->setStatusCode(201);
    }

    public function updateGenre(UpdateGenreRequest $request, Genres $genre): GenreResource
    {
        return new GenreResource($this->catalog->updateGenre($genre, $request->validated(), $request->user()));
    }

    public function destroyGenre(Request $request, Genres $genre): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.delete'), 403);

        $this->catalog->deleteGenre($genre, $request->user());

        return response()->json(['data' => ['deleted' => true]]);
    }

    public function castCrew(ListCastCrewRequest $request): JsonResponse
    {
        $result = $this->catalog->listCastCrew($request->validated());

        return response()->json([
            'data' => CastCrewResource::collection($result['items']->getCollection())->resolve($request),
            'meta' => $result['meta'],
        ]);
    }

    public function storeCastCrew(StoreCastCrewRequest $request): JsonResponse
    {
        $member = $this->catalog->createCastCrew($request->validated(), $request->user());

        return (new CastCrewResource($member))->response()->setStatusCode(201);
    }

    public function updateCastCrew(UpdateCastCrewRequest $request, CastCrew $castCrew): CastCrewResource
    {
        return new CastCrewResource($this->catalog->updateCastCrew($castCrew, $request->validated(), $request->user()));
    }

    public function destroyCastCrew(Request $request, CastCrew $castCrew): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.delete'), 403);

        $this->catalog->deleteCastCrew($castCrew, $request->user());

        return response()->json(['data' => ['deleted' => true]]);
    }
}
