<?php

namespace App\Http\Requests\API\Finance;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

final class AddRoyaltyAdjustmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'finance.royalties.manage');
    }

    public function rules(): array
    {
        return [
            'amount_minor' => ['required', 'integer'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ];
    }
}
