<?php

namespace App\Contracts\Repositories;

use App\Models\AdminContentReviewSubmission;
use App\Models\ContentSuitabilityCriterion;
use Illuminate\Database\Eloquent\Collection;

interface ContentSuitabilityRepositoryInterface
{
    /**
     * @return Collection<int, ContentSuitabilityCriterion>
     */
    public function listCriteria(bool $includeDisabled): Collection;

    /**
     * @return Collection<int, ContentSuitabilityCriterion>
     */
    public function lockEnabledCriteria(): Collection;

    public function createCriterion(array $attributes): ContentSuitabilityCriterion;

    public function findCriterionForUpdate(string $id): ContentSuitabilityCriterion;

    public function countEnabledCriteria(): int;

    public function findSubmission(int $submissionId): AdminContentReviewSubmission;

    public function findSubmissionForUpdate(int $submissionId): AdminContentReviewSubmission;
}
