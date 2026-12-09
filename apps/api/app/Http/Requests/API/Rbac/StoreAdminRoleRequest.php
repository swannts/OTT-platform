<?php

namespace App\Http\Requests\API\Rbac;

use App\Policies\AdminRolePolicy;
use Illuminate\Foundation\Http\FormRequest;

class StoreAdminRoleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return app(AdminRolePolicy::class)->create($this->user());
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'min:2', 'max:191'],
            'description' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['sometimes', 'boolean'],
            'permissions' => ['sometimes', 'array', 'max:100'],
            'permissions.*' => ['required', 'string', 'distinct'],
        ];
    }
}
