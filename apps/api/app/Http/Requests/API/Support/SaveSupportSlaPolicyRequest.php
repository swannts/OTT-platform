<?php

namespace App\Http\Requests\API\Support;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

final class SaveSupportSlaPolicyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null
            && ExplicitPermission::allows($this->user(), 'support.tickets.manage')
            && ExplicitPermission::allows($this->user(), 'support.sla.manage');
    }

    public function rules(): array
    {
        return [
            'first_response_minutes' => ['required', 'integer', 'min:1', 'max:10080'],
            'resolution_minutes' => ['required', 'integer', 'min:1', 'max:10080'],
            'is_active' => ['required', 'boolean'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ];
    }
}
