<?php

namespace App\Http\Requests\API\LiveTv;

use App\Support\Rbac\ExplicitPermission;

final class UpdateLiveTvChannelRequest extends SaveLiveTvChannelRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'operations.livetv.schedule.manage')
            || ExplicitPermission::allows($this->user(), 'content.update');
    }

    public function rules(): array
    {
        return $this->baseRules(false);
    }
}
