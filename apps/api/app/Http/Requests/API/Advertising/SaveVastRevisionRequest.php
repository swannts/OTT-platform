<?php

namespace App\Http\Requests\API\Advertising;

use App\Contracts\Repositories\VastCampaignRepositoryInterface;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

abstract class SaveVastRevisionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function snapshotRules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:255'],
            'type' => ['required', Rule::in(['pre-roll', 'mid-roll', 'post-roll'])],
            'url' => ['required', 'url:http,https', 'max:2048'],
            'duration' => ['nullable', 'string', 'max:16', 'regex:/^\d{1,3}:[0-5]\d$/'],
            'target_type' => ['required', Rule::in(array_keys(VastCampaignRepositoryInterface::TARGET_TABLES))],
            'target_selection' => ['required', 'array', 'min:1', 'max:100'],
            'target_selection.*' => ['required', 'uuid', 'regex:/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', 'distinct'],
            'enable_skip' => ['required', 'boolean'],
            'skip_after' => ['nullable', 'required_if:enable_skip,1', 'string', 'regex:/^\d{1,3}:[0-5]\d$/'],
            'status' => ['required', 'boolean'],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ];
    }
}
