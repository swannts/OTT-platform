<?php

namespace App\Http\Requests\API\Operations;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

final class SaveTranslationOverrideRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'settings.general.manage');
    }

    public function rules(): array
    {
        return [
            'locale' => ['required', 'in:en,bn'],
            'translation_key' => ['required', 'string', 'max:120'],
            'translation_value' => ['required', 'string', 'max:2000'],
        ];
    }
}
