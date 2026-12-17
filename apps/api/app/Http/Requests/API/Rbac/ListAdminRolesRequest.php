<?php

namespace App\Http\Requests\API\Rbac;

use App\Policies\AdminRolePolicy;
use Illuminate\Foundation\Http\FormRequest;

class ListAdminRolesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return app(AdminRolePolicy::class)->viewAny($this->user());
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('active') && is_string($this->input('active'))) {
            $normalized = strtolower(trim($this->input('active')));
            if ($normalized === 'true') {
                $this->merge(['active' => true]);
            } elseif ($normalized === 'false') {
                $this->merge(['active' => false]);
            }
        }
    }

    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'nullable', 'string', 'max:125'],
            'scope' => ['sometimes', 'string', 'in:system,custom'],
            'active' => ['sometimes', 'boolean'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
