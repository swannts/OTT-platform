<?php

namespace App\Contracts\Services;

use App\Models\User;

interface AdminCmsBlogServiceInterface
{
    /** @param array<string, mixed> $filters @return array<string, mixed> */
    public function blogs(array $filters): array;

    public function blogBySlug(string $slug): object;

    public function revisionById(string $id): object;

    /** @param array<string, mixed> $filters @return array<string, mixed> */
    public function revisions(array $filters): array;

    /** @param array<string, mixed> $data */
    public function createDraft(User $actor, array $data): object;

    /** @param array<string, mixed> $data */
    public function updateDraft(User $actor, string $id, array $data): object;

    public function submit(User $actor, string $id): object;

    public function decide(User $actor, string $id, string $decision, ?string $note): object;
}
