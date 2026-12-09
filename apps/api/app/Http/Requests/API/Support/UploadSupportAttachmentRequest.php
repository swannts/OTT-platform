<?php

namespace App\Http\Requests\API\Support;

use App\Http\Requests\API\ApiFormRequest;
use App\Support\Rbac\ExplicitPermission;

final class UploadSupportAttachmentRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && ExplicitPermission::allows($this->user(), 'support.tickets.manage');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'max:10240', 'mimes:pdf,png,jpg,jpeg,webp,txt,csv,log,json'],
        ];
    }
}
