<?php

namespace App\Http\Requests\API\Subscriptions;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class SimulateSubscriptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::SUBSCRIPTIONS_VIEW);
    }

    public function rules(): array
    {
        return [
            'plan_id' => ['required', 'integer', 'exists:plan,id'],
            'required_plan_level' => ['required', 'integer', 'min:0'],
            'profile_count' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'device_count' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'stream_count' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'requested_video_quality' => ['sometimes', 'integer', 'in:480,720,1080,1440,2160'],
        ];
    }
}
