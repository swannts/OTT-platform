<?php

namespace App\Http\Requests\API\Subscriptions;

use Modules\Coupon\Models\Coupon;

final class UpdateCouponRequest extends SaveCouponRequest
{
    public function rules(): array
    {
        $coupon = $this->route('coupon');
        $couponId = $coupon instanceof Coupon ? (int) $coupon->id : (is_numeric($coupon) ? (int) $coupon : null);

        return $this->couponRules($couponId, true);
    }
}
