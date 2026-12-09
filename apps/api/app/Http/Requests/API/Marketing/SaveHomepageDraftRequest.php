<?php

namespace App\Http\Requests\API\Marketing;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

class SaveHomepageDraftRequest extends FormRequest
{
    use ConcernsHomepageRules;

    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'marketing.banners.manage');
    }

    public function rules(): array
    {
        return $this->homepageRules();
    }
}
