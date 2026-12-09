<?php

namespace App\Http\Requests\API\Subscriptions;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class ShowSubscriberDetailRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::SUBSCRIPTIONS_SUBSCRIBERS_VIEW);
    }

    public function rules(): array
    {
        return [];
    }
}
