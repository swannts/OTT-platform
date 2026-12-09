<?php

namespace App\Http\Requests\API\Content;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

final class ListContentWorkflowQueueRequest extends FormRequest
{
    public function authorize(): bool
    {
        $status = $this->input('status', 'in_review');

        return $status === 'approved'
            ? ExplicitPermission::allows($this->user(), 'content.publish') || ExplicitPermission::allows($this->user(), 'content.reject')
            : ExplicitPermission::allows($this->user(), 'content.review');
    }

    public function rules(): array
    {
        return [
            'status' => ['sometimes', 'in:in_review,approved'],
            'content_type' => ['sometimes', 'in:entertainment,video,episode'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
