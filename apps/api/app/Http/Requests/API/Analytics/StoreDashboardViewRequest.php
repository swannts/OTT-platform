<?php

namespace App\Http\Requests\API\Analytics;

use App\Http\Requests\API\ApiFormRequest;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class StoreDashboardViewRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && (
            ExplicitPermission::allows($this->user(), Permissions::ANALYTICS_AUDIENCE_VIEW)
            || ExplicitPermission::allows($this->user(), Permissions::ANALYTICS_REVENUE_VIEW)
            || ExplicitPermission::allows($this->user(), Permissions::ANALYTICS_CONTENT_VIEW)
        );
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $canonicalKeys = DB::table('analytics_metric_definitions')->pluck('metric_key')->all();

        return [
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'scope' => ['sometimes', 'string', 'in:personal,department'],
            'department_id' => ['sometimes', 'nullable', 'uuid'],
            'widgets' => ['required', 'array', 'min:1', 'max:24'],
            'widgets.*.metric_key' => $canonicalKeys !== []
                ? ['required', 'string', 'max:64', Rule::in($canonicalKeys)]
                : ['required', 'string', 'max:64'],
            'widgets.*.chart_type' => ['required', 'string', 'in:kpi,line,area,bar,donut,pie,heatmap,table,sparkline,gauge'],
            'widgets.*.size' => ['sometimes', 'string', 'in:sm,md,lg,xl'],
            'filters' => ['sometimes', 'nullable', 'array'],
            'is_default' => ['sometimes', 'boolean'],
        ];
    }
}
