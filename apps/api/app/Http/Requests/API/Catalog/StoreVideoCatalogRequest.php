<?php

namespace App\Http\Requests\API\Catalog;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;

final class StoreVideoCatalogRequest extends SaveVideoCatalogRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::CONTENT_CREATE);
    }

    public function rules(): array
    {
        return $this->baseRules(false);
    }
}
