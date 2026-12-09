<?php

namespace App\Http\Requests\API\Finance;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class ExportFinancePaymentsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::FINANCE_REPORTS_EXPORT);
    }

    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'string', 'max:191'],
            'gateway' => ['sometimes', 'string', 'max:32'],
            'status' => ['sometimes', 'string', 'in:paid,initiated,failed,pending'],
        ];
    }
}
