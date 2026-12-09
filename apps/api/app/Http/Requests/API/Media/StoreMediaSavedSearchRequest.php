<?php

namespace App\Http\Requests\API\Media;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreMediaSavedSearchRequest extends FormRequest
{
    private const FILTER_KEYS = 'search,status,provider,category,quality_status,resolution,language,attached,uploaded_from,uploaded_to,sort,sort_dir';

    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::MEDIA_VIEW);
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:80'],
            'filters' => ['required', 'array:'.self::FILTER_KEYS],
            'is_shared' => ['sometimes', 'boolean'],
            'filters.search' => ['sometimes', 'nullable', 'string', 'max:120'],
            'filters.status' => ['sometimes', 'nullable', Rule::in(['uploaded', 'queued', 'processing', 'ready', 'failed'])],
            'filters.provider' => ['sometimes', 'nullable', Rule::in(['local', 'bunny'])],
            'filters.category' => ['sometimes', 'nullable', Rule::in(['movie', 'episode', 'trailer', 'teaser', 'standalone_video', 'promotional_video', 'audio', 'subtitle', 'poster', 'backdrop', 'thumbnail', 'artwork', 'other', 'video'])],
            'filters.quality_status' => ['sometimes', 'nullable', Rule::in(['pending_inspection', 'technical_failed', 'awaiting_manual_review', 'approved', 'rejected', 'reprocessing_required'])],
            'filters.resolution' => ['sometimes', 'nullable', 'regex:/^(sd|hd|fhd|4k|uhd|\d{2,5}x\d{2,5})$/i'],
            'filters.language' => ['sometimes', 'nullable', 'string', 'max:12', 'regex:/^[A-Za-z0-9-]+$/'],
            'filters.attached' => ['sometimes', 'nullable', 'boolean'],
            'filters.uploaded_from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'filters.uploaded_to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'filters.sort' => ['sometimes', 'nullable', Rule::in(['created_at', 'original_name', 'size_bytes', 'status', 'duration'])],
            'filters.sort_dir' => ['sometimes', 'nullable', Rule::in(['asc', 'desc'])],
        ];
    }
}
