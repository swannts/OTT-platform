<?php

namespace App\Contracts\Repositories;

use App\Models\AdminContentReviewSubmission;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

interface ContentWorkflowRepositoryInterface
{
    /**
     * @return EloquentCollection<int, Model>
     */
    public function searchPublished(string $contentType, string $search, int $limit = 20): EloquentCollection;

    public function paginateSubmissions(string $contentType, string $status, int $perPage, string $search = ''): LengthAwarePaginator;

    public function paginateAllSubmissions(string $status, int $perPage, string $search = ''): LengthAwarePaginator;

    /**
     * @param list<string|int> $ids
     * @return Collection<string, Model>
     */
    public function findContentMapByIds(string $contentType, array $ids): Collection;

    public function findContentOrFail(string $contentType, string $contentId, bool $lock = false): Model;

    public function findLatestSubmissionForUpdate(string $contentType, string $contentId): ?AdminContentReviewSubmission;

    public function createSubmission(array $attributes): AdminContentReviewSubmission;

    public function findSubmissionOrFail(int $submissionId, bool $lock = false): AdminContentReviewSubmission;
}
