<?php

namespace App\Http\Requests\API\Tasks;

use Illuminate\Foundation\Http\FormRequest;

class StoreRecurringTaskRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'min:3', 'max:191'],
            'cadence' => ['required', 'in:daily,weekly,monthly'],
            'priority' => ['required', 'in:low,medium,normal,high,urgent'],
            'assigned_to' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'next_run_at' => ['required', 'date'],
        ];
    }
}
