<?php

namespace App\Http\Requests\API\LiveTv;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

abstract class SaveLiveTvScheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::OPERATIONS_LIVETV_SCHEDULE_MANAGE);
    }

    public function rules(): array
    {
        return [
            'channel_id' => ['required', 'string', 'max:64', 'exists:live_tv_channel,id'],
            'title' => ['required', 'string', 'max:180'],
            'title_bn' => ['nullable', 'string', 'max:180'],
            'description' => ['nullable', 'string', 'max:5000'],
            'description_bn' => ['nullable', 'string', 'max:5000'],
            'program_type' => ['required', 'in:program,prayer,news,event,break'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            if (strtotime((string) $this->input('ends_at')) - strtotime((string) $this->input('starts_at')) > 86400) {
                $validator->errors()->add('ends_at', 'An EPG entry cannot exceed 24 hours.');
            }
        });
    }
}
