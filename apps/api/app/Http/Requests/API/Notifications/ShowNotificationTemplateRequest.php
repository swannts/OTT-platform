<?php

namespace App\Http\Requests\API\Notifications;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

class ShowNotificationTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'marketing.notifications.manage');
    }

    public function rules(): array
    {
        return [];
    }
}
