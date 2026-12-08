<?php

namespace App\Services\Content;

use App\Models\ContentSuitabilityCriterion;
use Illuminate\Support\Collection;

final class ContentSuitabilityService
{
    public const LEVELS = ['none', 'mild', 'moderate', 'high', 'not_applicable'];

    public function activeCriteria(bool $lock = false): Collection
    {
        $query = ContentSuitabilityCriterion::query()->where('enabled', true)->orderBy('sort_order')->orderBy('id');
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->get();
    }

    public function criteriaHash(Collection $criteria): string
    {
        $snapshot = $criteria->map(fn (ContentSuitabilityCriterion $criterion): array => [
            'id' => (string) $criterion->id,
            'code' => $criterion->code,
            'label' => $criterion->label,
            'label_bn' => $criterion->label_bn,
            'guidance' => $criterion->guidance,
            'sort_order' => (int) $criterion->sort_order,
        ])->values()->all();

        return hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    public function assertAssessmentCurrent(?array $assessment, Collection $criteria): void
    {
        abort_if($criteria->isEmpty(), 409, 'At least one active suitability criterion is required before approval.');
        abort_if(! $assessment, 409, 'Complete the editorial suitability checklist before approval.');
        abort_unless(isset($assessment['criteria_hash']) && hash_equals($this->criteriaHash($criteria), (string) $assessment['criteria_hash']), 409, 'Suitability criteria changed; reassess this submission before approval.');

        $answers = collect($assessment['answers'] ?? []);
        $expected = $criteria->map(fn (ContentSuitabilityCriterion $criterion): string => (string) $criterion->id)->sort()->values();
        $actual = $answers->pluck('criterion_id')->map(fn ($id): string => (string) $id)->sort()->values();
        abort_unless($actual->all() === $expected->all() && $answers->every(fn ($answer): bool => is_array($answer) && in_array($answer['level'] ?? null, self::LEVELS, true)), 409, 'The suitability checklist is incomplete or invalid; reassess this submission.');
    }
}
