<?php

namespace App\Http\Requests\API\LiveTv;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

final class TransitionLiveTvScheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'operations.livetv.schedule.manage');
    }

    public function rules(): array
    {
        return [
            'status' => ['required', 'in:live,completed,cancelled'],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
