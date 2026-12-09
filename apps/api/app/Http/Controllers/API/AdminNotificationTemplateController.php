<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminNotificationTemplateServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Notifications\ListNotificationTemplatesRequest;
use App\Http\Requests\API\Notifications\ShowNotificationTemplateRequest;
use App\Http\Requests\API\Notifications\UpdateNotificationTemplateRequest;
use Illuminate\Http\JsonResponse;

final class AdminNotificationTemplateController extends Controller
{
    public function __construct(
        private readonly AdminNotificationTemplateServiceInterface $service,
    ) {
    }

    public function index(ListNotificationTemplatesRequest $request): JsonResponse
    {
        return response()->json($this->service->index($request->validated()));
    }

    public function show(ShowNotificationTemplateRequest $request, int $template): JsonResponse
    {
        return response()->json($this->service->show($template));
    }

    public function update(UpdateNotificationTemplateRequest $request, int $template): JsonResponse
    {
        return response()->json($this->service->update($request->user(), $template, $request->validated()));
    }
}
