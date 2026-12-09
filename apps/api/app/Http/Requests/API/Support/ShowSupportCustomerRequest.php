<?php

namespace App\Http\Requests\API\Support;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

final class ShowSupportCustomerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && ExplicitPermission::allows($this->user(), 'support.accounts.view');
    }

    public function rules(): array
    {
        return [];
    }
}
