<?php

namespace App\Http\Requests\API\Advertising;

use Illuminate\Foundation\Http\FormRequest;

final class SubmitVastRevisionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [];
    }
}
