<?php

namespace App\Http\Requests\API\Cms;

class UpdateCmsPageRevisionRequest extends BaseCmsPageRevisionRequest
{
    protected function isCreating(): bool
    {
        return false;
    }
}
