<?php

namespace App\Http\Requests\API\Support;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class EscalateSupportTicketRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && ExplicitPermission::allows($this->user(), Permissions::SUPPORT_TICKETS_MANAGE);
    }

    public function rules(): array
    {
        return [
            'target' => ['required', 'in:finance,technical_operations'],
            'reason' => ['required', 'string', 'max:2000'],
        ];
    }
}
