<?php

namespace App\Http\Requests\API\Advertising;

use App\Http\Requests\API\ApiFormRequest;
use App\Support\Rbac\ExplicitPermission;

final class ApproveHomepageExperimentRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && ExplicitPermission::allows($this->user(), 'advertising.campaigns.approve');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [];
    }
}
