<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Admin\AdminApprovalInboxService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AdminApprovalInboxController extends Controller
{
    public function index(Request $request, AdminApprovalInboxService $inbox): JsonResponse
    {
        $filters = $request->validate([
            'domain' => ['sometimes', 'string', 'in:content,acquisition,media,media_quality,campaigns,refunds,expenses,budgets,partners,faqs,blogs,advertising,privacy'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:20'],
            'per_page' => ['sometimes', 'integer', 'min:10', 'max:50'],
        ]);

        $result = $inbox->pending(
            $request->user(),
            $filters['domain'] ?? null,
            (int) ($filters['page'] ?? 1),
            (int) ($filters['per_page'] ?? 25),
        );

        return response()->json($result);
    }
}
