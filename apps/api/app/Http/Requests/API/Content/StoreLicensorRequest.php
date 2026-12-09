<?php

namespace App\Http\Requests\API\Content;

final class StoreLicensorRequest extends SaveLicensorRequest
{
    public function rules(): array
    {
        return $this->baseRules(false);
    }
}
