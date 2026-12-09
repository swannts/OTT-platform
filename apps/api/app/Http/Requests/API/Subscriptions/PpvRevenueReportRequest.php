<?php

namespace App\Http\Requests\API\Subscriptions;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class PpvRevenueReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::PPV_OPERATIONS_VIEW)
            && ExplicitPermission::allows($this->user(), Permissions::FINANCE_PAYMENTS_VIEW);
    }

    public function rules(): array
    {
        return [];
    }
}
