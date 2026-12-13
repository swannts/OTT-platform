<?php

namespace App\Http\Resources\API\Content;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

final class ContentWorkflowQueueItemResource extends JsonResource
{
    public function __construct(
        mixed $resource,
        private readonly Collection $contentMap,
        private readonly string $contentType,
    ) {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        $contentType = $this->contentType === 'all' ? $this->content_type : $this->contentType;
        $map = $this->contentType === 'all' ? $this->contentMap->get($contentType, collect()) : $this->contentMap;
        $item = $map->get((string) $this->content_id);

        return [
            'id' => $this->id,
            'content_id' => $this->content_id,
            'revision' => $this->revision,
            'status' => $this->status,
            'submitted_by' => $this->submitter ? [
                'id' => $this->submitter->id,
                'name' => trim(($this->submitter->first_name ?? '').' '.($this->submitter->last_name ?? '')) ?: $this->submitter->email,
            ] : null,
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'revision_kind' => $this->revision_kind ?? 'initial',
            'proposed_changes' => $this->proposed_changes,
            'submission_reason' => $this->submission_reason,
            'suitability_assessment' => $this->suitability_assessment,
            'content' => $item ? (new WorkflowContentSummaryResource($item, $contentType))->resolve($request) : null,
        ];
    }
}
