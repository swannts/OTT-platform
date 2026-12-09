<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\ContentReleaseCalendarServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Content\ListContentReleaseCalendarRequest;
use App\Http\Resources\API\Content\ContentReleaseCalendarResource;
use Illuminate\Http\JsonResponse;

final class AdminContentReleaseCalendarController extends Controller
{
    public function __construct(
        private readonly ContentReleaseCalendarServiceInterface $releaseCalendar,
    ) {}

    public function index(ListContentReleaseCalendarRequest $request): JsonResponse
    {
        $page = $this->releaseCalendar->listReleases($request->validated());

        return response()->json([
            'data' => ContentReleaseCalendarResource::collection($page->items())->resolve(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
            'basis' => 'catalog_release_date_not_a_separate_publication_timestamp',
        ]);
    }
}
