<?php

namespace App\Http\Requests\API\Analytics;

use Illuminate\Foundation\Http\FormRequest;

class ExportAnalyticsCsvRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'group' => ['required', 'in:audience,subscriptions,content,revenue,playback'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date'],
            'content_type' => ['sometimes', 'nullable', 'in:movie,tvshow,episode,video,livetv'],
            'content_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'platform' => ['sometimes', 'nullable', 'string', 'max:32'],
        ];
    }
}
