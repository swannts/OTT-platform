<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminGeneralSettingsServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Settings\UpdateGeneralSettingsRequest;
use Illuminate\Http\JsonResponse;

final class AdminGeneralSettingsController extends Controller
{
    public function __construct(
        private readonly AdminGeneralSettingsServiceInterface $service,
    ) {
    }

    public function show(): JsonResponse
    {
        return response()->json(['data' => $this->service->show()]);
    }

    public function update(UpdateGeneralSettingsRequest $request): JsonResponse
    {
        $validated = $request->validated();

        return response()->json([
            'data' => $this->service->update($request->user(), $validated['settings'], $validated['reason']),
        ]);
    }
}
