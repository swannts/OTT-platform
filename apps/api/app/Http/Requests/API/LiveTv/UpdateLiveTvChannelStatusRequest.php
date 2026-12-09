<?php

namespace App\Http\Requests\API\LiveTv;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

final class UpdateLiveTvChannelStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'operations.livetv.takedown');
    }

    public function rules(): array
    {
        return [
            'status' => ['required', 'boolean'],
            'reason' => ['required', 'string', 'min:8', 'max:500'],
        ];
    }
}
