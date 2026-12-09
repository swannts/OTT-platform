<?php

namespace App\Http\Requests\API\Marketing;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class HomepageCatalogRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'marketing.banners.manage');
    }

    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'nullable', 'string', 'max:120'],
            'content_type' => ['sometimes', Rule::in(['movie', 'tvshow', 'live_tv', 'pay_per_view'])],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }
}
