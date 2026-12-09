<?php

namespace App\Http\Requests\API\Operations;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

final class EnterpriseOpsOverviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'settings.general.manage')
            || ExplicitPermission::allows($this->user(), 'operations.health.view');
    }

    public function rules(): array
    {
        return [];
    }
}
