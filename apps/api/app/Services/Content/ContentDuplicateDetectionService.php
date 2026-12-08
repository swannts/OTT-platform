<?php

namespace App\Services\Content;

use Illuminate\Database\Eloquent\Builder;
use Modules\Entertainment\Models\Entertainment;
use Modules\Episode\Models\Episode;
use Modules\Video\Models\Video;

final class ContentDuplicateDetectionService
{
    /** @param list<string> $titles
     *  @return list<array{id:string,content_type:string,name:string,name_bn:?string,type:?string,status:bool}>
     */
    public function find(array $titles, string $contentType, ?string $excludeId = null): array
    {
        $models = [
            ['model' => Entertainment::class, 'content_type' => 'entertainment', 'type' => null],
            ['model' => Video::class, 'content_type' => 'video', 'type' => 'video'],
            ['model' => Episode::class, 'content_type' => 'episode', 'type' => 'episode'],
        ];

        $results = [];
        foreach ($models as $source) {
            $model = $source['model'];
            $query = $model::query()->select(['id', 'name', 'name_bn', 'status']);
            if ($source['content_type'] === 'video') {
                $query->where('type', 'video');
            }
            if ($excludeId !== null && $source['content_type'] === $contentType) {
                $query->where($query->getModel()->getQualifiedKeyName(), '<>', $excludeId);
            }

            $query->where(function (Builder $builder) use ($titles): void {
                foreach ($titles as $index => $title) {
                    $term = addcslashes($title, '%_\\');
                    $method = $index === 0 ? 'where' : 'orWhere';
                    $builder->{$method}(function (Builder $titleQuery) use ($term): void {
                        $titleQuery->where('name', 'like', $term.'%')
                            ->orWhere('name_bn', 'like', $term.'%');
                    });
                }
            });

            foreach ($query->orderByDesc('status')->orderBy('name')->limit(8)->get() as $item) {
                $results[] = [
                    'id' => (string) $item->getKey(),
                    'content_type' => $source['content_type'],
                    'name' => (string) $item->getRawOriginal('name'),
                    'name_bn' => $item->getAttribute('name_bn'),
                    'type' => $source['type'] === 'episode' ? 'episode' : ($item->getAttribute('type') ?: $source['type']),
                    'status' => (bool) $item->getAttribute('status'),
                ];
            }
        }

        return array_slice($results, 0, 20);
    }
}
