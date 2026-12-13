<?php

namespace App\Contracts\Services;

use App\Models\AdminContentReviewSubmission;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

interface AdminContentWorkflowServiceInterface
{
    /**
     * @return EloquentCollection<int, Model>
     */
    public function searchPublished(string $contentType, string $search): EloquentCollection;

    /**
     * @return array{submissions: LengthAwarePaginator, content_map: Collection<string, Collection<string, Model>|Model>, content_type: string}
     */
    public function queue(array $filters): array;

    /**
     * @return list<array<string, mixed>>
     */
    public function findDuplicates(array $data): array;

    /**
     * @return array{submission: AdminContentReviewSubmission, item: Model, content_type: string}
     */
    public function submit(User $actor, string $contentId, string $contentType, ?string $requestId): array;

    /**
     * @return array{submission: AdminContentReviewSubmission, item: Model, content_type: string}
     */
    public function submitPublishedRevision(User $actor, string $contentType, string $contentId, array $data, ?string $requestId): array;

    /**
     * @return array{submission: AdminContentReviewSubmission, item: Model, content_type: string}
     */
    public function approve(User $actor, int $submissionId, ?string $note, ?string $requestId): array;

    /**
     * @return array{submission: AdminContentReviewSubmission, item: Model, content_type: string}
     */
    public function reject(User $actor, int $submissionId, string $note, ?string $requestId): array;

    /**
     * @return array{submission: AdminContentReviewSubmission, item: Model, content_type: string}
     */
    public function publish(User $actor, int $submissionId, ?string $requestId): array;

    /**
     * @return array<string, mixed>
     */
    public function publicationReadiness(int $submissionId): array;
}
