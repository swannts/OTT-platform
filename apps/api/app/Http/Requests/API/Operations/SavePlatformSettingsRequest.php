<?php

namespace App\Http\Requests\API\Operations;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

final class SavePlatformSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'settings.general.manage');
    }

    public function rules(): array
    {
        return [
            'settings' => ['required', 'array'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ];
    }
}
