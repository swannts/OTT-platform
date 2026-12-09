<?php

namespace App\Http\Requests\API\Notifications;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateNotificationTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::MARKETING_NOTIFICATIONS_MANAGE);
    }

    public function rules(): array
    {
        return [
            'status' => ['sometimes', 'boolean'],
            'channels' => ['sometimes', 'array'],
            'channels.IS_MAIL' => ['sometimes', 'boolean'],
            'channels.PUSH_NOTIFICATION' => ['sometimes', 'boolean'],
            'language' => ['required', Rule::in(['en', 'bn'])],
            'user_type' => ['required', Rule::in(['user', 'admin', 'demo_admin'])],
            'mapping.subject' => ['sometimes', 'nullable', 'string', 'max:255'],
            'mapping.template_detail' => ['sometimes', 'nullable', 'string', 'max:50000'],
            'mapping.notification_subject' => ['sometimes', 'nullable', 'string', 'max:255'],
            'mapping.notification_template_detail' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'mapping.notification_message' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'mapping.notification_link' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'mapping.status' => ['sometimes', 'boolean'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ];
    }
}
