<?php

namespace App\Http\Requests\API\Media;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class ProbeMediaProviderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::MEDIA_VIEW);
    }

    public function rules(): array
    {
        return [
            'provider' => ['sometimes', 'string', 'in:bunny,local,s3,r2'],
        ];
    }
}
