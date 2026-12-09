<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminSupportResponseTemplateServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Support\ListSupportResponseTemplatesRequest;
use App\Http\Requests\API\Support\StoreSupportResponseTemplateRequest;
use App\Http\Requests\API\Support\UpdateSupportResponseTemplateRequest;
use App\Http\Resources\API\Support\SupportResponseTemplateResource;
use Illuminate\Http\JsonResponse;

final class AdminSupportResponseTemplateController extends Controller
{
    public function __construct(
        private readonly AdminSupportResponseTemplateServiceInterface $templates,
    ) {}

    public function index(ListSupportResponseTemplatesRequest $request): JsonResponse
    {
        $items = $this->templates->listTemplates($request->user());

        return response()->json([
            'data' => SupportResponseTemplateResource::collection($items)->resolve($request),
        ]);
    }

    public function store(StoreSupportResponseTemplateRequest $request): JsonResponse
    {
        $template = $this->templates->createTemplate($request->user(), $request->validated());

        return response()->json([
            'data' => (new SupportResponseTemplateResource($template))->resolve($request),
        ], 201);
    }

    public function update(UpdateSupportResponseTemplateRequest $request, string $template): JsonResponse
    {
        $updated = $this->templates->updateTemplate($request->user(), $template, $request->validated());

        return response()->json([
            'data' => (new SupportResponseTemplateResource($updated))->resolve($request),
        ]);
    }
}
