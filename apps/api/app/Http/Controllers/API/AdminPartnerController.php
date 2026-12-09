<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\API\Partners\DecidePartnerRequest;
use App\Http\Requests\API\Partners\ListPartnersRequest;
use App\Http\Requests\API\Partners\SavePartnerRequest;
use App\Http\Requests\API\Partners\ShowPartnerRequest;
use App\Http\Requests\API\Partners\SubmitPartnerRequest;
use App\Services\Admin\AdminPartnerService;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Http\JsonResponse;

final class AdminPartnerController extends Controller
{
    public function __construct(
        private readonly AdminPartnerService $partners,
        private readonly AdminAuditLogger $audit,
    ) {
    }

    public function index(ListPartnersRequest $request): JsonResponse
    {
        return response()->json($this->partners->index($request->user(), $request->validated()));
    }

    public function show(ShowPartnerRequest $request, string $partner): JsonResponse
    {
        return response()->json(['data' => $this->partners->show($request->user(), $partner)]);
    }

    public function store(SavePartnerRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->partners->create($request->user(), $request->validatedPayload(), $this->audit)], 201);
    }

    public function update(SavePartnerRequest $request, string $partner): JsonResponse
    {
        return response()->json(['data' => $this->partners->update($request->user(), $partner, $request->validatedPayload(), $this->audit)]);
    }

    public function submit(SubmitPartnerRequest $request, string $partner): JsonResponse
    {
        return response()->json(['data' => $this->partners->submit($request->user(), $partner, trim($request->validated('reason')), $this->audit)]);
    }

    public function decide(DecidePartnerRequest $request, string $partner): JsonResponse
    {
        $data = $request->validated();

        return response()->json(['data' => $this->partners->decide($request->user(), $partner, $data['decision'], trim($data['reason']), $this->audit)]);
    }
}
