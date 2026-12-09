<?php

namespace App\Http\Resources\API\Finance;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

final class FinanceBudgetVersionResource extends JsonResource
{
    public function __construct(
        mixed $resource,
        private readonly Collection $claimTotals,
    ) {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        $approvedKey = $this->period.'|'.$this->category.'|'.$this->currency.'|approved';
        $pendingKey = $this->period.'|'.$this->category.'|'.$this->currency.'|pending_approval';

        return [
            'id' => $this->id,
            'scope_id' => $this->scope_id,
            'revision' => (int) $this->revision,
            'period' => $this->period,
            'category' => $this->category,
            'currency' => $this->currency,
            'amount_minor' => (string) $this->amount_minor,
            'status' => $this->status,
            'approved_claims_minor' => (string) ($this->claimTotals->get($approvedKey)->total_minor ?? 0),
            'pending_claims_minor' => (string) ($this->claimTotals->get($pendingKey)->total_minor ?? 0),
            'submission_reason' => $this->submission_reason,
            'submitted_by' => (int) $this->submitted_by,
            'submitter_name' => trim(($this->submitter_first_name ?? '').' '.($this->submitter_last_name ?? '')) ?: $this->submitter_email,
            'reviewed_by' => $this->reviewed_by ? (int) $this->reviewed_by : null,
            'reviewer_name' => trim(($this->reviewer_first_name ?? '').' '.($this->reviewer_last_name ?? '')) ?: $this->reviewer_email,
            'reviewed_at' => $this->reviewed_at,
            'decision_reason' => $this->decision_reason,
            'created_at' => $this->created_at,
        ];
    }
}
