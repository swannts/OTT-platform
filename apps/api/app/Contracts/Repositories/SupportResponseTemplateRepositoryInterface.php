<?php

namespace App\Contracts\Repositories;

use Illuminate\Support\Collection;

interface SupportResponseTemplateRepositoryInterface
{
    public function listTemplates(bool $onlyActive): Collection;

    public function findForUpdate(string $id): ?object;

    public function insert(array $attributes): void;

    public function update(string $id, array $attributes): void;
}
