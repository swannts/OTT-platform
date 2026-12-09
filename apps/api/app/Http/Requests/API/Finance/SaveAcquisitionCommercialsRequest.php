<?php

namespace App\Http\Requests\API\Finance;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class SaveAcquisitionCommercialsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::LICENSING_ACQUISITION_MANAGE);
    }

    public function rules(): array
    {
        return [
            'budget_minor' => ['required', 'integer', 'min:0'],
            'approved_cost_minor' => ['sometimes', 'integer', 'min:0'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'signed_contract_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'licensor_document_ref' => ['sometimes', 'nullable', 'string', 'max:255'],
            'obligations' => ['sometimes', 'nullable', 'array'],
        ];
    }
}
