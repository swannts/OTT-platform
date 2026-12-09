<?php

namespace App\Http\Requests\API\Support;

use App\Http\Requests\API\ApiFormRequest;
use App\Support\Rbac\ExplicitPermission;

final class ReplySupportTicketRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && ExplicitPermission::allows($this->user(), 'support.tickets.manage');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'message' => ['required', 'string', 'min:2', 'max:5000'],
        ];
    }
}
