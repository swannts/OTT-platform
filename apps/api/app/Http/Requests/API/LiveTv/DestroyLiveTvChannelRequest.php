<?php

namespace App\Http\Requests\API\LiveTv;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class DestroyLiveTvChannelRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::OPERATIONS_LIVETV_SCHEDULE_MANAGE)
            || ExplicitPermission::allows($this->user(), Permissions::CONTENT_DELETE);
    }

    public function rules(): array
    {
        return [];
    }
}
