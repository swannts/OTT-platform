<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminPayPerViewOperationsServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Ppv\ListPayPerViewOperationsRequest;
use App\Http\Resources\API\Ppv\PayPerViewOfferResource;
use Illuminate\Http\JsonResponse;

final class AdminPayPerViewOperationsController extends Controller
{
    public function __construct(
        private readonly AdminPayPerViewOperationsServiceInterface $ppv,
    ) {}

    public function index(ListPayPerViewOperationsRequest $request): JsonResponse
    {
        $result = $this->ppv->listOffers($request->validated());
        $page = $result['page'];
        $counts = $result['counts'];

        $data = collect($page->items())->map(
            fn (object $offer): array => (new PayPerViewOfferResource($offer, $counts))->resolve($request)
        );

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }
}
