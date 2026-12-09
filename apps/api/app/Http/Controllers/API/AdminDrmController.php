<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\DrmConfigurationServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Media\IssueDrmLicenseRequest;
use App\Http\Requests\API\Media\UpdateDrmConfigurationRequest;
use App\Http\Resources\API\Media\DrmConfigurationResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class AdminDrmController extends Controller
{
    public function __construct(
        private readonly DrmConfigurationServiceInterface $drmService,
    ) {}

    public function updateConfiguration(UpdateDrmConfigurationRequest $request): DrmConfigurationResource
    {
        return new DrmConfigurationResource(
            $this->drmService->updateConfiguration($request->validated(), $request->user())
        );
    }

    public function issueLicense(IssueDrmLicenseRequest $request): Response|JsonResponse
    {
        return $this->drmService->issueLicense($request);
    }
}
