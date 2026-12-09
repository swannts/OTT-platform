<?php

namespace App\Http\Requests\API\Content;

final class UpdateLicensorRequest extends SaveLicensorRequest
{
    public function rules(): array
    {
        return $this->baseRules(true);
    }
}
