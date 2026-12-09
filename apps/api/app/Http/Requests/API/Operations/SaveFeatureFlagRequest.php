<?php

namespace App\Http\Requests\API\Operations;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

final class SaveFeatureFlagRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'settings.general.manage');
    }

    public function rules(): array
    {
        return [
            'flag_key' => ['required', 'string', 'max:64'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'is_enabled' => ['required', 'boolean'],
        ];
    }
}
