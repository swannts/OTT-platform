<?php

namespace App\Http\Requests\API\Catalog;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BulkImportCatalogRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::CONTENT_CREATE);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'entity_type' => ['required', 'string', Rule::in(['movies', 'tvshows', 'seasons', 'episodes', 'videos', 'cast_crew', 'genres'])],
            'file' => ['required', 'file', 'mimes:csv,xlsx,xls', 'max:10240'],
            'cast_crew_type' => ['sometimes', 'string', Rule::in(['actor', 'director'])],
        ];
    }
}
