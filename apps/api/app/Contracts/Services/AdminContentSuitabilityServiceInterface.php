<?php

namespace App\Contracts\Services;

use App\Models\ContentSuitabilityCriterion;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

interface AdminContentSuitabilityServiceInterface
{
    /**
     * @return Collection<int, ContentSuitabilityCriterion>
     */
    public function listCriteria(User $actor, bool $includeDisabled): Collection;

    /**
     * @param array<string, mixed> $data
     */
    public function createCriterion(User $actor, array $data): ContentSuitabilityCriterion;

    /**
     * @param array<string, mixed> $data
     */
    public function updateCriterion(User $actor, string $criterionId, array $data): ContentSuitabilityCriterion;

    /**
     * @return array{criteria: Collection<int, ContentSuitabilityCriterion>, criteria_hash: string, assessment: mixed}
     */
    public function getAssessment(int $submissionId): array;

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function saveAssessment(User $actor, int $submissionId, array $data): array;
}
