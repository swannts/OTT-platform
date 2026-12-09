<?php

namespace App\Http\Requests\API\Advertising;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class StoreHomepageExperimentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::MARKETING_CAMPAIGNS_MANAGE);
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:191'],
            'target_region' => ['required', 'string', 'max:16'],
            'target_device' => ['required', 'in:all,web,mobile,tv'],
            'traffic_split_pct' => ['required', 'integer', 'min:1', 'max:99'],
            'variant_a' => ['sometimes', 'nullable', 'array'],
            'variant_b' => ['sometimes', 'nullable', 'array'],
        ];
    }
}
