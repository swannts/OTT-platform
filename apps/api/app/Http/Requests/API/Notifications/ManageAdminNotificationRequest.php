<?php

namespace App\Http\Requests\API\Notifications;

use Illuminate\Foundation\Http\FormRequest;

class ManageAdminNotificationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [];
    }
}
