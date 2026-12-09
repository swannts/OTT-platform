<?php

namespace App\Services\Marketing;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class HomepagePayPerViewCatalogService
{
    /** @return array<int, array{table: string, type: string, access_column: string, type_column: ?string, localized: bool}> */
    private function sources(): array
    {
        return [
            ['table' => 'entertainments', 'type' => 'movie', 'access_column' => 'movie_access', 'type_column' => 'type', 'localized' => true],
            ['table' => 'entertainments', 'type' => 'tvshow', 'access_column' => 'movie_access', 'type_column' => 'type', 'localized' => true],
            ['table' => 'videos', 'type' => 'video', 'access_column' => 'access', 'type_column' => null, 'localized' => true],
            ['table' => 'seasons', 'type' => 'season', 'access_column' => 'access', 'type_column' => null, 'localized' => false],
            ['table' => 'episodes', 'type' => 'episode', 'access_column' => 'access', 'type_column' => null, 'localized' => true],
        ];
    }

    public function query(?string $search = null): Builder
    {
        $queries = [];
        foreach ($this->sources() as $source) {
            $nameBn = $source['localized'] ? 'name_bn' : DB::raw('NULL as name_bn');
            $query = DB::table($source['table'])
                ->where($source['access_column'], 'pay-per-view')
                ->where('status', 1)
                ->whereNull('deleted_at');
            if ($source['type_column'] !== null) $query->where($source['type_column'], $source['type']);
            $queries[] = $query->select([
                'id', 'name', $nameBn, 'poster_url as poster_image', DB::raw("'{$source['type']}' as type"),
            ]);
        }

        $union = array_shift($queries);
        foreach ($queries as $query) $union->unionAll($query);
        $catalog = DB::query()->fromSub($union, 'ppv_homepage_catalog');
        if ($search !== null && trim($search) !== '') {
            $term = '%'.addcslashes(trim($search), '%_\\').'%';
            $catalog->where(fn ($builder) => $builder->where('name', 'like', $term)->orWhere('name_bn', 'like', $term));
        }

        return $catalog->orderBy('name')->orderBy('type')->orderBy('id');
    }

    /**
     * Returns eligible selected records. Duplicate IDs across source tables remain duplicated
     * so callers can reject ambiguous catalog identities rather than silently choosing one.
     *
     * @return array<int, array{id: string, name: string, name_bn: ?string, poster_image: ?string, type: string}>
     */
    public function findActiveItems(array $ids): array
    {
        $items = [];
        foreach ($this->sources() as $source) {
            $query = DB::table($source['table'])->where($source['access_column'], 'pay-per-view')
                ->where('status', 1)->whereNull('deleted_at');
            if ($source['type_column'] !== null) $query->where($source['type_column'], $source['type']);
            $columns = ['id', 'name', 'poster_url'];
            if ($source['localized']) $columns[] = 'name_bn';
            foreach ($query->whereIn('id', $ids)->get($columns) as $item) {
                $items[] = [
                    'id' => (string) $item->id,
                    'name' => (string) ($item->name ?? ''),
                    'name_bn' => $source['localized'] ? $item->name_bn : null,
                    'poster_image' => $item->poster_url,
                    'type' => $source['type'],
                ];
            }
        }

        return $items;
    }
}
