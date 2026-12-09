<?php

namespace App\Http\Requests\API\Subscriptions;

final class StoreCouponRequest extends SaveCouponRequest
{
    public function rules(): array
    {
        return $this->couponRules(null, false);
    }
}
