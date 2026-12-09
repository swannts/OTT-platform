<?php

namespace App\Http\Requests\API\Support;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

final class LogSupportFirstResponseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && ExplicitPermission::allows($this->user(), 'support.tickets.manage');
    }

    public function rules(): array
    {
        return [
            'channel' => ['required', 'in:email,phone,live_chat,other'],
            'summary' => ['required', 'string', 'min:3', 'max:2000'],
        ];
    }
}
