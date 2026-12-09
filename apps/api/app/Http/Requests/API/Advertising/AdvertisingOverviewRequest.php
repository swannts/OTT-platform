<?php

namespace App\Http\Requests\API\Advertising;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

final class AdvertisingOverviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'advertising.campaigns.view');
    }

    public function rules(): array
    {
        return [];
    }
}
