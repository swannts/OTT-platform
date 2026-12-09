<?php

namespace App\Http\Requests\API\Approvals;

use Illuminate\Foundation\Http\FormRequest;

class ViewApprovalAssignmentHistoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [];
    }
}
