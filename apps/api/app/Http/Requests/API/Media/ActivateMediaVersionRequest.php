<?php

namespace App\Http\Requests\API\Media;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class ActivateMediaVersionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::MEDIA_VERSION_ACTIVATE);
    }

    public function rules(): array
    {
        return [];
    }
}
