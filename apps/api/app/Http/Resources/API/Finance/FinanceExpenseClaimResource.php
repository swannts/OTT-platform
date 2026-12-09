<?php

namespace App\Http\Resources\API\Finance;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class FinanceExpenseClaimResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'supplier_name' => $this->supplier_name,
            'supplier_invoice_number' => $this->supplier_invoice_number,
            'category' => $this->category,
            'description' => $this->description,
            'amount_minor' => (string) $this->amount_minor,
            'currency' => $this->currency,
            'incurred_on' => $this->incurred_on,
            'evidence_reference' => $this->evidence_reference,
            'submission_reason' => $this->submission_reason,
            'status' => $this->status,
            'submitted_by' => (int) $this->submitted_by,
            'reviewed_by' => $this->reviewed_by ? (int) $this->reviewed_by : null,
            'reviewed_at' => $this->reviewed_at,
            'decision_reason' => $this->decision_reason,
            'created_at' => $this->created_at,
        ];
    }
}
