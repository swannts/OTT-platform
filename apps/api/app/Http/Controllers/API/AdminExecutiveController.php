<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\ExecutiveAnalyticsServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Executive\ExecutiveOverviewRequest;
use App\Http\Requests\API\Executive\SaveExecutiveTargetRequest;
use App\Http\Resources\API\Executive\ExecutiveOverviewResource;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Http\JsonResponse;

class AdminExecutiveController extends Controller
{
    public function __construct(
        private readonly ExecutiveAnalyticsServiceInterface $analytics,
    ) {}

    public function overview(ExecutiveOverviewRequest $request): ExecutiveOverviewResource
    {
        abort_unless(
            ExplicitPermission::allows($request->user(), Permissions::ANALYTICS_REVENUE_VIEW)
                || ExplicitPermission::allows($request->user(), Permissions::ADMIN_DASHBOARD_VIEW),
            403
        );

        $filters = $request->validated();
        $period = $filters['period'] ?? now('UTC')->format('Y-m');

        return new ExecutiveOverviewResource($this->analytics->overview($period));
    }

    public function saveTarget(
        SaveExecutiveTargetRequest $request,
        AdminAuditLogger $audit,
    ): JsonResponse {
        abort_unless(ExplicitPermission::allows($request->user(), Permissions::FINANCE_BUDGETS_MANAGE), 403);
        $data = $request->validated();

        $this->analytics->saveTarget($data, $request->user()->getKey());
        $audit->record(
            $request->user(),
            'executive.target.saved',
            'executive_business_target',
            $data['period'].':'.$data['department'].':'.$data['metric_key'],
            null,
            $data
        );

        return response()->json(['message' => 'Business target saved.']);
    }
}
