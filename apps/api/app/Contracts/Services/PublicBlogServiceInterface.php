<?php

namespace App\Contracts\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

interface PublicBlogServiceInterface
{
    public function index(array $filters): LengthAwarePaginator;

    public function show(string $slugOrId): ?array;

    public function categories(): Collection;
}
