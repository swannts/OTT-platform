<?php

namespace App\Http\Requests\API\Tasks;

use Illuminate\Foundation\Http\FormRequest;

class ListTasksRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'scope' => ['sometimes', 'in:assigned,created,department,all'],
            'status' => ['sometimes', 'in:open,in_progress,completed,cancelled'],
            'priority' => ['sometimes', 'in:low,medium,normal,high,urgent'],
            'deadline' => ['sometimes', 'in:overdue,upcoming'],
            'search' => ['sometimes', 'nullable', 'string', 'min:2', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
