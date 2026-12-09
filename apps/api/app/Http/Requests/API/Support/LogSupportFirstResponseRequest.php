<?php

namespace App\Http\Requests\API\Support;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class LogSupportFirstResponseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && ExplicitPermission::allows($this->user(), Permissions::SUPPORT_TICKETS_MANAGE);
    }

    public function rules(): array
    {
        return [
            'channel' => ['required', 'in:email,phone,live_chat,other'],
            'summary' => ['required', 'string', 'min:3', 'max:2000'],
        ];
    }
}
