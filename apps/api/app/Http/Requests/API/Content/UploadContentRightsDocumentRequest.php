<?php

namespace App\Http\Requests\API\Content;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

final class UploadContentRightsDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'content.schedule');
    }

    public function rules(): array
    {
        return [
            'document' => ['required', 'file', 'mimes:pdf,doc,docx', 'max:25600'],
        ];
    }
}
