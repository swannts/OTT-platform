<?php

namespace App\Http\Requests\API\Analytics;

use App\Http\Requests\API\ApiFormRequest;
use App\Support\Rbac\ExplicitPermission;

final class StoreContentCostRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && ExplicitPermission::allows($this->user(), 'finance.budgets.manage');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'period' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'content_type' => ['required', 'string', 'in:movie,tvshow,season,episode,video,livetv'],
            'content_id' => ['required', 'integer', 'min:1'],
            'cost_category' => ['required', 'string', 'in:acquisition,production,licensing,marketing,transcoding,storage,cdn,localization,other'],
            'amount_minor' => ['required', 'integer', 'min:1'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'source_ref' => ['sometimes', 'nullable', 'string', 'max:120'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
