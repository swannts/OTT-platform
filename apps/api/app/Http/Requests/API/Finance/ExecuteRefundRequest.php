<?php

namespace App\Http\Requests\API\Finance;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class ExecuteRefundRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::FINANCE_REFUNDS_APPROVE);
    }

    public function rules(): array
    {
        $manualResolution = $this->input('manual_resolution');
        $confirmResubmit = $this->boolean('confirm_resubmit', false);

        $rules = [
            'revoke_entitlement' => ['sometimes', 'boolean'],
            'confirm_resubmit' => ['sometimes', 'boolean'],
            'provider_refund_id' => ['sometimes', 'nullable', 'string', 'max:191'],
            'manual_resolution' => ['sometimes', 'nullable', 'in:confirm_succeeded,confirm_failed'],
            'manual_reconciliation_note' => [$manualResolution ? 'required' : 'nullable', 'string', 'min:20', 'max:2000'],
            'evidence_reference' => [$manualResolution ? 'required' : 'nullable', 'string', 'min:5', 'max:191'],
        ];

        if ($confirmResubmit) {
            $rules['reconciliation_note'] = ['required', 'string', 'min:10', 'max:1000'];
        }

        return $rules;
    }
}
