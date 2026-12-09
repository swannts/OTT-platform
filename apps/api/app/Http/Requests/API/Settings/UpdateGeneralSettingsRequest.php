<?php

namespace App\Http\Requests\API\Settings;

use App\Services\Settings\AdminGeneralSettingsService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateGeneralSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $rules = [
            'settings' => ['required', 'array', 'min:1'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ];

        $settingsInput = $this->input('settings');
        if (is_array($settingsInput)) {
            foreach (AdminGeneralSettingsService::FIELDS as $name => $definition) {
                if (array_key_exists($name, $settingsInput)) {
                    $rules["settings.{$name}"] = $definition['rules'];
                }
            }
        }

        return $rules;
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $settingsInput = $this->input('settings');
            if (! is_array($settingsInput)) {
                return;
            }
            $unknown = array_diff(array_keys($settingsInput), array_keys(AdminGeneralSettingsService::FIELDS));
            if ($unknown !== []) {
                $validator->errors()->add('settings', 'One or more setting keys are not editable here.');
            }
        });
    }
}
