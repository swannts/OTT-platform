<?php

namespace App\Http\Requests\API\Advertising;

use Illuminate\Foundation\Http\FormRequest;

final class PauseVastCampaignRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ];
    }
}
