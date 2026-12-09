<?php

namespace App\Http\Requests\API\Cms;

class UpdateCmsFaqRevisionRequest extends BaseCmsFaqRevisionRequest
{
    protected function isCreating(): bool
    {
        return false;
    }
}
