<?php

namespace App\Http\Requests\API\LiveTv;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class TransitionLiveTvScheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::OPERATIONS_LIVETV_SCHEDULE_MANAGE);
    }

    public function rules(): array
    {
        return [
            'status' => ['required', 'in:live,completed,cancelled'],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
