<?php

namespace App\Http\Requests\API\Marketing;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class ScheduleHomepageRequest extends FormRequest
{
    use ConcernsHomepageRules;

    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::MARKETING_BANNERS_MANAGE);
    }

    public function rules(): array
    {
        return array_merge([
            'scheduled_at' => ['required', 'date', 'after:now'],
        ], $this->homepageRules());
    }
}
