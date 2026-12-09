<?php

namespace App\Http\Requests\API\Support;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

final class ListSupportTicketsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && ExplicitPermission::allows($this->user(), 'support.tickets.manage');
    }

    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'string', 'max:120'],
            'status' => ['sometimes', 'in:open,in_progress,waiting_customer,escalated,resolved,closed'],
            'priority' => ['sometimes', 'in:low,normal,high,urgent'],
            'category' => ['sometimes', 'in:account,billing,playback,device,subscription,general'],
            'assigned_to' => ['sometimes', 'regex:/^(unassigned|[1-9][0-9]*)$/'],
            'escalated' => ['sometimes', 'in:0,1'],
            'sla' => ['sometimes', 'in:breached,unconfigured,unverified'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
