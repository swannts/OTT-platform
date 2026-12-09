<?php

namespace App\Http\Requests\API\Media;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class ShowMediaAssetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::MEDIA_VIEW)
            || ExplicitPermission::allows($this->user(), Permissions::MEDIA_PREVIEW);
    }

    public function rules(): array
    {
        return [];
    }
}
