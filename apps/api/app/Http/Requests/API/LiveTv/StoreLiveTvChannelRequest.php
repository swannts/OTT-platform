<?php

namespace App\Http\Requests\API\LiveTv;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;

final class StoreLiveTvChannelRequest extends SaveLiveTvChannelRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::OPERATIONS_LIVETV_SCHEDULE_MANAGE)
            || ExplicitPermission::allows($this->user(), Permissions::CONTENT_CREATE);
    }

    public function rules(): array
    {
        return $this->baseRules(true);
    }
}
