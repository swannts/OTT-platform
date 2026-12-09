<?php

namespace App\Http\Requests\API\Automation;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAutomationRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:3', 'max:120'],
            'trigger_type' => ['sometimes', Rule::in(['support.sla_breached', 'operations.incident_created'])],
            'breach_kind' => ['required', Rule::in(['first_response', 'resolution', 'created'])],
            'action_type' => ['sometimes', Rule::in(['notify_ticket_assignee', 'create_assignee_task', 'notify_incident_assignee', 'create_incident_task'])],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ];
    }
}
