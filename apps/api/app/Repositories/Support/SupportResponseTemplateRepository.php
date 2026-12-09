<?php

namespace App\Repositories\Support;

use App\Contracts\Repositories\SupportResponseTemplateRepositoryInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class SupportResponseTemplateRepository implements SupportResponseTemplateRepositoryInterface
{
    public function listTemplates(bool $onlyActive): Collection
    {
        $query = DB::table('support_response_templates');
        if ($onlyActive) {
            $query->where('is_active', true);
        }

        return $query->select(['id', 'title', 'title_bn', 'category', 'body_en', 'body_bn', 'is_active'])
            ->orderBy('category')
            ->orderBy('title')
            ->orderBy('id')
            ->get();
    }

    public function findForUpdate(string $id): ?object
    {
        return DB::table('support_response_templates')->where('id', $id)->lockForUpdate()->first();
    }

    public function insert(array $attributes): void
    {
        DB::table('support_response_templates')->insert($attributes);
    }

    public function update(string $id, array $attributes): void
    {
        DB::table('support_response_templates')->where('id', $id)->update($attributes);
    }
}
