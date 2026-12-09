<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminNotificationsServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Notifications\ListAdminNotificationsRequest;
use App\Http\Requests\API\Notifications\ManageAdminNotificationRequest;
use App\Http\Resources\API\Notifications\AdminNotificationResource;
use Illuminate\Http\JsonResponse;

class AdminNotificationsController extends Controller
{
    public function __construct(
        private readonly AdminNotificationsServiceInterface $service,
    ) {
    }

    public function counts(ManageAdminNotificationRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->service->counts($request->user())]);
    }

    public function index(ListAdminNotificationsRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $result = $this->service->index(
            $request->user(),
            $validated['status'] ?? 'all',
            (int) ($validated['per_page'] ?? 20)
        );
        $page = $result['page'];

        return response()->json([
            'data' => AdminNotificationResource::collection($page->items())->resolve($request),
            'counts' => $result['counts'],
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function markRead(ManageAdminNotificationRequest $request, string $notification): JsonResponse
    {
        $record = $this->service->markRead($request->user(), $notification);

        return response()->json(['data' => (new AdminNotificationResource($record))->resolve($request)]);
    }

    public function markAllRead(ManageAdminNotificationRequest $request): JsonResponse
    {
        $this->service->markAllRead($request->user());

        return response()->json(['message' => 'Unread notifications marked as read.']);
    }

    public function archive(ManageAdminNotificationRequest $request, string $notification): JsonResponse
    {
        $record = $this->service->archive($request->user(), $notification);

        return response()->json(['data' => (new AdminNotificationResource($record))->resolve($request)]);
    }

    public function restore(ManageAdminNotificationRequest $request, string $notification): JsonResponse
    {
        $record = $this->service->restore($request->user(), $notification);

        return response()->json(['data' => (new AdminNotificationResource($record))->resolve($request)]);
    }
}
