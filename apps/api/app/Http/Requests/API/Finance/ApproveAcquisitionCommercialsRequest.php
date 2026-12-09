<?php

namespace App\Http\Requests\API\Finance;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

final class ApproveAcquisitionCommercialsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'licensing.acquisition.approve');
    }

    public function rules(): array
    {
        return [];
    }
}
