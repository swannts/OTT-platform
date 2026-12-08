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
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\CastCrew\Models\CastCrew;
use Modules\Genres\Models\Genres;

class AdminCatalogTaxonomyController extends Controller
{
    public function __construct(
        private readonly AdminCatalogSupport $support,
    ) {}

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
            $term = $this->support->likeTerm($filters['search']);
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
            'meta' => $this->support->paginationMeta($items),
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
            $term = $this->support->likeTerm($filters['search']);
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
            'meta' => $this->support->paginationMeta($items),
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
}
