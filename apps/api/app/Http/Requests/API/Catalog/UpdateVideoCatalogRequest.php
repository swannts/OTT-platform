<?php

namespace App\Http\Requests\API\Catalog;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;

final class UpdateVideoCatalogRequest extends SaveVideoCatalogRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::CONTENT_UPDATE);
    }

    public function rules(): array
    {
        return $this->baseRules(true);
    }
}
