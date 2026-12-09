<?php

namespace App\Http\Requests\API\LiveTv;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;

final class UpdateLiveTvChannelRequest extends SaveLiveTvChannelRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::OPERATIONS_LIVETV_SCHEDULE_MANAGE)
            || ExplicitPermission::allows($this->user(), Permissions::CONTENT_UPDATE);
    }

    public function rules(): array
    {
        return $this->baseRules(false);
    }
}
