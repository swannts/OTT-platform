<?php

namespace App\Http\Requests\API\Catalog;

use App\Support\Rbac\ExplicitPermission;

final class StoreVideoCatalogRequest extends SaveVideoCatalogRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'content.create');
    }

    public function rules(): array
    {
        return $this->baseRules(false);
    }
}
