<?php

namespace App\Http\Requests\API\Advertising;

final class UpdateVastRevisionRequest extends SaveVastRevisionRequest
{
    public function rules(): array
    {
        return $this->snapshotRules();
    }
}
