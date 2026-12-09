<?php

namespace App\Http\Resources\API\Content;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class ContentWorkflowSubmissionResource extends JsonResource
{
    public function __construct(
        mixed $resource,
        private readonly Model $item,
        private readonly string $contentType,
    ) {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'content_id' => $this->content_id,
            'revision' => $this->revision,
            'status' => $this->status,
            'revision_kind' => $this->revision_kind ?? 'initial',
            'proposed_changes' => $this->proposed_changes,
            'submission_reason' => $this->submission_reason,
            'suitability_assessment' => $this->suitability_assessment,
            'note' => $this->review_note,
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'reviewed_at' => $this->reviewed_at?->toIso8601String(),
            'content' => (new WorkflowContentSummaryResource($this->item, $this->contentType))->resolve($request),
        ];
    }
}
