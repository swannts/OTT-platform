<?php

namespace App\Http\Requests\API\Cms;

class StoreCmsFaqRevisionRequest extends BaseCmsFaqRevisionRequest
{
    protected function isCreating(): bool
    {
        return true;
    }
}
