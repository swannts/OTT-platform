<?php

namespace App\Http\Requests\API\Catalog;

use App\Support\Rbac\ExplicitPermission;

final class UpdateVideoCatalogRequest extends SaveVideoCatalogRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'content.update');
    }

    public function rules(): array
    {
        return $this->baseRules(true);
    }
}
