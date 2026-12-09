<?php

namespace App\Http\Requests\API\Marketing;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

class PreviewHomepageRequest extends FormRequest
{
    use ConcernsHomepageRules;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        if ($this->user() && ExplicitPermission::allows($this->user(), 'marketing.banners.manage')) {
            return $this->homepageRules();
        }

        return [];
    }
}
