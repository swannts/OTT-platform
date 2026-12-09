<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminAuditServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Rbac\AdminAuditFilterRequest;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminAuditController extends Controller
{
    public function __construct(
        private readonly AdminAuditServiceInterface $service,
    ) {
    }

    public function index(AdminAuditFilterRequest $request): JsonResponse
    {
        return response()->json($this->service->index($request->validated()));
    }

    public function export(AdminAuditFilterRequest $request): StreamedResponse
    {
        return $this->service->export($request->validated());
    }
}
