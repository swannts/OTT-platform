<?php

namespace App\Http\Requests\API\Subscriptions;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Modules\Coupon\Models\Coupon;

abstract class SaveCouponRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::SUBSCRIPTIONS_COUPONS_MANAGE);
    }

    protected function couponRules(?int $couponId = null, bool $partial = false): array
    {
        $required = $partial ? ['sometimes', 'required'] : ['required'];

        return [
            'code' => [...$required, 'string', 'max:64', 'alpha_dash', 'unique:coupons,code'.($couponId ? ','.$couponId : '')],
            'discount' => [...$required, 'numeric', 'min:0'],
            'discount_type' => [...$required, 'in:fixed,percentage'],
            'max_redemptions' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:10000000'],
            'per_user_limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000'],
            'start_date' => ['sometimes', 'nullable', 'date'],
            'expire_date' => ['sometimes', 'nullable', 'date', 'after_or_equal:start_date'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'status' => ['sometimes', 'boolean'],
            'subscription_plan_ids' => [...($partial ? ['sometimes'] : ['required']), 'array', 'min:1'],
            'subscription_plan_ids.*' => ['integer', 'distinct', 'exists:plan,id'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $coupon = $this->route('coupon');
            $couponId = $coupon instanceof Coupon ? (int) $coupon->id : (is_numeric($coupon) ? (int) $coupon : null);
            $discountType = $this->input('discount_type') ?? ($couponId ? Coupon::query()->whereKey($couponId)->value('discount_type') : null);
            if ($discountType === 'percentage' && $this->has('discount') && (float) $this->input('discount') > 100) {
                $validator->errors()->add('discount', 'The discount must not be greater than 100.');
            }
        });
    }
}
