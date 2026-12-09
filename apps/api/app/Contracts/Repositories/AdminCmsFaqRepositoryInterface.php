<?php

namespace App\Contracts\Repositories;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface AdminCmsFaqRepositoryInterface
{
    /** @param array<string, mixed> $filters */
    public function paginateFaqs(array $filters): LengthAwarePaginator;

    /** @param array<string, mixed> $filters */
    public function paginateRevisions(array $filters): LengthAwarePaginator;

    public function findActiveFaqByPublicId(string $publicId): ?object;

    public function lockActiveFaqById(int $id): ?object;

    public function lockRevisionById(string $id): ?object;

    /** @param array<string, mixed> $attributes */
    public function insertRevision(array $attributes): void;

    /** @param array<string, mixed> $attributes */
    public function updateRevision(string $id, array $attributes): void;

    /** @param array<string, mixed> $attributes */
    public function updateFaq(int $id, array $attributes): void;

    /** @param array<string, mixed> $attributes */
    public function insertFaq(array $attributes): int;

    public function findRevisionPayload(string $id): ?object;
}
