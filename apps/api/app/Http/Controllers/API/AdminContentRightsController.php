<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminContentRightsServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Content\DeactivateContentRightsRequest;
use App\Http\Requests\API\Content\DownloadContentRightsDocumentRequest;
use App\Http\Requests\API\Content\ListContentRightsRequest;
use App\Http\Requests\API\Content\ReplaceContentRightsRequest;
use App\Http\Requests\API\Content\StoreContentRightsRequest;
use App\Http\Requests\API\Content\UpdateContentRightsRequest;
use App\Http\Requests\API\Content\UploadContentRightsDocumentRequest;
use App\Http\Resources\API\Content\ContentRightsContractResource;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class AdminContentRightsController extends Controller
{
    public function __construct(
        private readonly AdminContentRightsServiceInterface $rights,
    ) {}

    public function index(ListContentRightsRequest $request): JsonResponse
    {
        $page = $this->rights->listContracts($request->validated());
        $page->getCollection()->transform(fn ($contract): array => (new ContentRightsContractResource($contract))->resolve());

        return response()->json($page);
    }

    public function store(StoreContentRightsRequest $request): JsonResponse
    {
        $contract = $this->rights->createContract($request->user(), $request->validated());

        return response()->json([
            'data' => (new ContentRightsContractResource($contract))->resolve(),
        ], 201);
    }

    public function update(UpdateContentRightsRequest $request, int $contract): JsonResponse
    {
        $updated = $this->rights->updateContract($request->user(), $contract, $request->validated());

        return response()->json([
            'data' => (new ContentRightsContractResource($updated))->resolve(),
        ]);
    }

    public function deactivate(DeactivateContentRightsRequest $request, int $contract): JsonResponse
    {
        $deactivated = $this->rights->deactivateContract($request->user(), $contract, $request->validated());

        return response()->json([
            'data' => (new ContentRightsContractResource($deactivated))->resolve(),
        ]);
    }

    public function replace(ReplaceContentRightsRequest $request, int $contract): JsonResponse
    {
        $replacement = $this->rights->replaceContract($request->user(), $contract, $request->validated());

        return response()->json([
            'data' => (new ContentRightsContractResource($replacement))->resolve(),
            'replaced_contract_id' => $contract,
        ], 201);
    }

    public function uploadDocument(UploadContentRightsDocumentRequest $request, int $contract): JsonResponse
    {
        $this->rights->uploadDocument($request->user(), $contract, $request->file('document'));

        return response()->json(['data' => ['id' => $contract, 'document_attached' => true]]);
    }

    public function downloadDocument(DownloadContentRightsDocumentRequest $request, int $contract): StreamedResponse
    {
        return $this->rights->downloadDocument($request->user(), $contract);
    }
}
