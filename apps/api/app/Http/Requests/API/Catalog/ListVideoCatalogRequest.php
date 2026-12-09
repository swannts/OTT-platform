<?php

namespace App\Http\Requests\API\Catalog;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ListVideoCatalogRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::CONTENT_VIEW);
    }

    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'string', 'max:120'],
            'status' => ['sometimes', 'string', Rule::in(['draft', 'published'])],
            'access' => ['sometimes', 'string', Rule::in(['free', 'paid', 'pay-per-view'])],
            'media_source' => ['sometimes', 'string', Rule::in(['linked', 'missing'])],
            'artwork' => ['sometimes', 'string', Rule::in(['complete', 'missing'])],
            'review_status' => ['sometimes', 'string', Rule::in(['not_submitted', 'in_review', 'approved', 'rejected'])],
            'sort_by' => ['sometimes', 'string', Rule::in(['recently_updated', 'oldest_updated', 'title_asc', 'title_desc', 'release_newest', 'release_oldest'])],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
