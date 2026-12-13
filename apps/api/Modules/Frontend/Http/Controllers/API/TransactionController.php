<?php

namespace Modules\Frontend\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\Request;
use Modules\Frontend\Models\PayPerView;
use Modules\Frontend\Http\Resources\TransactionResource;

class TransactionController extends Controller
{
    /**
     * Get user's transaction history
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function transactionHistory(Request $request)
    {
        $payPerViews = PayPerView::where('user_id', $request->user()->id)
            ->with(['movie', 'episode', 'video','PayperviewTransaction'])
            ->orderBy('created_at', 'desc')
            ->paginate($request->per_page ?? 10);

        return ApiResponse::success(
            TransactionResource::collection($payPerViews),
            null,
            200,
            [
                'pagination' => [
                    'total' => $payPerViews->total(),
                    'per_page' => $payPerViews->perPage(),
                    'current_page' => $payPerViews->currentPage(),
                    'last_page' => $payPerViews->lastPage(),
                    'from' => $payPerViews->firstItem(),
                    'to' => $payPerViews->lastItem()
                ]
            ]
        );
    }
}
