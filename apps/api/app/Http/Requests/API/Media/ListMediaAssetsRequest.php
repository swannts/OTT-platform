<?php

namespace App\Http\Requests\API\Media;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class ListMediaAssetsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::MEDIA_VIEW);
    }

    public function rules(): array
    {
        return [
            'status' => ['sometimes', 'string', 'in:uploaded,queued,processing,ready,failed'],
            'category' => ['sometimes', 'string', 'in:movie,episode,trailer,teaser,standalone_video,promotional_video,audio,subtitle,poster,backdrop,thumbnail,artwork,other,video'],
            'quality_status' => ['sometimes', 'string', 'in:pending_inspection,technical_failed,awaiting_manual_review,approved,rejected,reprocessing_required'],
            'search' => ['sometimes', 'string', 'max:120'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'sort' => ['sometimes', 'string', 'in:created_at,original_name,size_bytes,status,duration'],
            'sort_dir' => ['sometimes', 'string', 'in:asc,desc'],
            'language' => ['sometimes', 'string', 'max:12'],
            'content_type' => ['sometimes', 'string', 'in:entertainment,episode,video'],
            'provider' => ['sometimes', 'string', 'in:local,bunny'],
            'resolution' => ['sometimes', 'string', 'regex:/^(sd|hd|fhd|4k|uhd|\d{2,5}x\d{2,5})$/i'],
            'content_id' => ['sometimes', 'string', 'max:64'],
            'uploaded_from' => ['sometimes', 'date'],
            'uploaded_to' => ['sometimes', 'date', 'after_or_equal:uploaded_from'],
            'attached' => ['sometimes', 'boolean'],
            'has_tracks' => ['sometimes', 'boolean'],
            'track_kind' => ['sometimes', 'string', 'in:audio,subtitle'],
        ];
    }
}
