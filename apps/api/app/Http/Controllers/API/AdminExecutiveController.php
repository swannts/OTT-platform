<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\API\Executive\SaveExecutiveTargetRequest;
use App\Services\Executive\ExecutiveAnalyticsService;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminExecutiveController extends Controller
{
    public function overview(Request $request, ExecutiveAnalyticsService $analytics): JsonResponse
    {
        abort_unless(
            ExplicitPermission::allows($request->user(), 'analytics.revenue.view')
                || ExplicitPermission::allows($request->user(), 'admin.dashboard.view'),
            403
        );

        $filters = $request->validate([
            'period' => ['sometimes', 'string', 'regex:/^\\d{4}-(0[1-9]|1[0-2])$/'],
        ]);
        $period = $filters['period'] ?? now('UTC')->format('Y-m');

        return response()->json(['data' => $analytics->overview($period)]);
    }

    public function saveTarget(
        SaveExecutiveTargetRequest $request,
        ExecutiveAnalyticsService $analytics,
        AdminAuditLogger $audit,
    ): JsonResponse {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.budgets.manage'), 403);
        $data = $request->validated();

        $analytics->saveTarget($data, $request->user()->getKey());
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
