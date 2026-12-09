<?php

namespace App\Http\Requests\API\Content;

use App\Repositories\Content\ContentRightsRepository;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

abstract class SaveContentRightsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::CONTENT_SCHEDULE);
    }

    public function rules(): array
    {
        return [
            'content_type' => ['required', Rule::in(array_keys(ContentRightsRepository::MODELS))],
            'content_id' => ['required', 'string', 'max:64'],
            'licensor' => ['required', 'string', 'max:180'],
            'contract_reference' => ['required', 'string', 'max:120'],
            'rights_start_date' => ['nullable', 'date'],
            'rights_end_date' => ['nullable', 'date'],
            'territory_codes' => ['required', 'array', 'min:1', 'max:249'],
            'territory_codes.*' => [
                'required',
                'string',
                'size:2',
                'regex:/^[A-Z]{2}$/',
                'distinct:strict',
                Rule::exists('countries', 'code')->where(fn ($query) => $query->where('status', 1)->whereNull('deleted_at')),
            ],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $start = $this->input('rights_start_date');
            $end = $this->input('rights_end_date');
            if (! empty($start) && ! empty($end) && $end < $start) {
                $validator->errors()->add('rights_end_date', 'The rights end date must be on or after the start date.');
            }
        });
    }
}
