<?php

namespace App\Http\Requests\API\Support;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

final class SupportSlaPoliciesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null
            && ExplicitPermission::allows($this->user(), 'support.tickets.manage')
            && ExplicitPermission::allows($this->user(), 'support.sla.manage');
    }

    public function rules(): array
    {
        return [];
    }
}
