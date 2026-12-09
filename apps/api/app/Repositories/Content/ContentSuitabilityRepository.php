<?php

namespace App\Repositories\Content;

use App\Contracts\Repositories\ContentSuitabilityRepositoryInterface;
use App\Models\AdminContentReviewSubmission;
use App\Models\ContentSuitabilityCriterion;
use Illuminate\Database\Eloquent\Collection;

final class ContentSuitabilityRepository implements ContentSuitabilityRepositoryInterface
{
    public function listCriteria(bool $includeDisabled): Collection
    {
        $query = ContentSuitabilityCriterion::query()->orderBy('sort_order')->orderBy('id');
        if (! $includeDisabled) {
            $query->where('enabled', true);
        }

        return $query->get();
    }

    public function lockEnabledCriteria(): Collection
    {
        return ContentSuitabilityCriterion::query()->where('enabled', true)->lockForUpdate()->get(['id']);
    }

    public function createCriterion(array $attributes): ContentSuitabilityCriterion
    {
        return ContentSuitabilityCriterion::query()->forceCreate($attributes);
    }

    public function findCriterionForUpdate(string $id): ContentSuitabilityCriterion
    {
        return ContentSuitabilityCriterion::query()->lockForUpdate()->findOrFail($id);
    }

    public function countEnabledCriteria(): int
    {
        return ContentSuitabilityCriterion::query()->where('enabled', true)->count();
    }

    public function findSubmission(int $submissionId): AdminContentReviewSubmission
    {
        return AdminContentReviewSubmission::query()->findOrFail($submissionId);
    }

    public function findSubmissionForUpdate(int $submissionId): AdminContentReviewSubmission
    {
        return AdminContentReviewSubmission::query()->lockForUpdate()->findOrFail($submissionId);
    }
}
