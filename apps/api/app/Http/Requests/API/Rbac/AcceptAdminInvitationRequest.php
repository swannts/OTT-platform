<?php

namespace App\Http\Requests\API\Rbac;

use Illuminate\Foundation\Http\FormRequest;

class AcceptAdminInvitationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'token' => ['required', 'string', 'size:64'],
            'first_name' => ['required', 'string', 'max:191'],
            'last_name' => ['nullable', 'string', 'max:191'],
            'password' => ['required', 'string', 'min:14', 'confirmed'],
        ];
    }
}
