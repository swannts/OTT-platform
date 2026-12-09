<?php

namespace App\Http\Requests\API\Rbac;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

class AdminAuditFilterRequest extends FormRequest
{
    public function authorize(): bool
    {
        $permission = $this->routeIs('*.export') || str_contains($this->path(), 'export')
            ? 'audit.export'
            : 'audit.view';

        return ExplicitPermission::allows($this->user(), $permission);
    }

    public function rules(): array
    {
        return [
            'actor_id' => ['sometimes', 'nullable', 'integer'],
            'action' => ['sometimes', 'nullable', 'string', 'max:125'],
            'resource_type' => ['sometimes', 'nullable', 'string', 'max:125'],
            'resource_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'outcome' => ['sometimes', 'nullable', 'in:success,failure'],
            'from' => ['sometimes', 'nullable', 'date'],
            'to' => ['sometimes', 'nullable', 'date', 'after_or_equal:from'],
            'per_page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
