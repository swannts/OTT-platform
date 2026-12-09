<?php

namespace App\Http\Requests\API\LiveTv;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

final class DestroyLiveTvChannelRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'operations.livetv.schedule.manage')
            || ExplicitPermission::allows($this->user(), 'content.delete');
    }

    public function rules(): array
    {
        return [];
    }
}
