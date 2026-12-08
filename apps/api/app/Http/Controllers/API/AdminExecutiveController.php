<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\ExecutiveAnalyticsServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Executive\ExecutiveOverviewRequest;
use App\Http\Requests\API\Executive\SaveExecutiveTargetRequest;
use App\Http\Resources\API\Executive\ExecutiveOverviewResource;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Http\JsonResponse;

class AdminExecutiveController extends Controller
{
    public function __construct(
        private readonly ExecutiveAnalyticsServiceInterface $analytics,
    ) {}

    public function overview(ExecutiveOverviewRequest $request): ExecutiveOverviewResource
    {
        abort_unless(
            ExplicitPermission::allows($request->user(), 'analytics.revenue.view')
                || ExplicitPermission::allows($request->user(), 'admin.dashboard.view'),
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
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.budgets.manage'), 403);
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
