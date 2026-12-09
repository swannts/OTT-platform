<?php

namespace App\Http\Requests\API\Support;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

abstract class SaveSupportResponseTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && ExplicitPermission::allows($this->user(), Permissions::SUPPORT_TEMPLATES_MANAGE);
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:120'],
            'title_bn' => ['required', 'string', 'max:120'],
            'category' => ['nullable', Rule::in(['account', 'billing', 'playback', 'device', 'subscription', 'general'])],
            'body_en' => ['required', 'string', 'min:3', 'max:5000'],
            'body_bn' => ['required', 'string', 'min:3', 'max:5000'],
            'is_active' => ['sometimes', 'boolean'],
            'reason' => ['required', 'string', 'min:8', 'max:500'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            foreach (['title', 'title_bn', 'body_en', 'body_bn', 'reason'] as $field) {
                if (trim((string) $this->input($field)) === '') {
                    $validator->errors()->add($field, 'This field cannot contain only whitespace.');
                }
            }
        });
    }
}
