<?php

namespace App\Http\Requests\API\Notifications;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class ShowNotificationTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::MARKETING_NOTIFICATIONS_MANAGE);
    }

    public function rules(): array
    {
        return [];
    }
}
