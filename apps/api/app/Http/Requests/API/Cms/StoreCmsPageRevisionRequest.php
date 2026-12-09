<?php

namespace App\Http\Requests\API\Cms;

class StoreCmsPageRevisionRequest extends BaseCmsPageRevisionRequest
{
    protected function isCreating(): bool
    {
        return true;
    }
}
