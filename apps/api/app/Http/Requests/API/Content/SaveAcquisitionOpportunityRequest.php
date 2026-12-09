<?php

namespace App\Http\Requests\API\Content;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

abstract class SaveAcquisitionOpportunityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::LICENSING_ACQUISITION_MANAGE);
    }

    public function rules(): array
    {
        return [
            'licensor_id' => ['required', 'uuid', 'exists:content_acquisition_licensors,id'],
            'content_type' => ['required', Rule::in(['movie', 'tvshow', 'documentary', 'video', 'short_form', 'other'])],
            'content_title' => ['required', 'string', 'min:1', 'max:255'],
            'content_title_bn' => ['nullable', 'string', 'max:255'],
            'synopsis' => ['nullable', 'string', 'max:15000'],
            'proposal_rationale' => ['required', 'string', 'min:8', 'max:5000'],
            'original_language' => ['nullable', 'string', 'max:12'],
            'territory_codes' => ['nullable', 'array', 'max:249'],
            'territory_codes.*' => [
                'required',
                'string',
                'size:2',
                'regex:/^[A-Z]{2}$/',
                'distinct:strict',
                Rule::exists('countries', 'code')->where(fn ($query) => $query->where('status', 1)->whereNull('deleted_at')),
            ],
            'proposed_rights_start_date' => ['nullable', 'date'],
            'proposed_rights_end_date' => ['nullable', 'date'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $start = $this->input('proposed_rights_start_date');
            $end = $this->input('proposed_rights_end_date');
            if (! empty($start) && ! empty($end) && $end < $start) {
                $validator->errors()->add('proposed_rights_end_date', 'The proposed end date must be on or after the proposed start date.');
            }
        });
    }
}
