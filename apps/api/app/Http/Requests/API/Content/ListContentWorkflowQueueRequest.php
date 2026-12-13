<?php

namespace App\Http\Requests\API\Content;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class ListContentWorkflowQueueRequest extends FormRequest
{
    public function authorize(): bool
    {
        $status = $this->input('status', 'in_review');

        return $status === 'approved'
            ? ExplicitPermission::allows($this->user(), Permissions::CONTENT_PUBLISH) || ExplicitPermission::allows($this->user(), Permissions::CONTENT_REJECT)
            : ExplicitPermission::allows($this->user(), Permissions::CONTENT_REVIEW);
    }

    public function rules(): array
    {
        return [
            'status' => ['sometimes', 'in:in_review,approved'],
            'content_type' => ['sometimes', 'in:all,entertainment,video,episode'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'search' => ['sometimes', 'string', 'max:120'],
        ];
    }
}
