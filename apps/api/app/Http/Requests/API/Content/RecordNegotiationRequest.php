<?php

namespace App\Http\Requests\API\Content;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class RecordNegotiationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::LICENSING_ACQUISITION_MANAGE);
    }

    public function rules(): array
    {
        return [
            'idempotency_key' => ['required', 'uuid'],
            'contact_method' => ['required', Rule::in(['email', 'phone', 'meeting', 'other'])],
            'summary' => ['required', 'string', 'min:8', 'max:5000'],
            'follow_up' => ['nullable', 'string', 'max:5000'],
            'create_follow_up_task' => ['sometimes', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            if ($this->boolean('create_follow_up_task') && empty($this->input('follow_up'))) {
                $validator->errors()->add('follow_up', 'Add follow-up details before creating a task.');
            }
        });
    }
}
