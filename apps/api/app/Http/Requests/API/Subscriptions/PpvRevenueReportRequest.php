<?php

namespace App\Http\Requests\API\Subscriptions;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

final class PpvRevenueReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'ppv.operations.view')
            && ExplicitPermission::allows($this->user(), 'finance.payments.view');
    }

    public function rules(): array
    {
        return [];
    }
}
