<?php

namespace App\Contracts\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\JsonResponse;

interface DrmConfigurationServiceInterface
{
    /**
     * @param array{drm_provider: string, drm_license_url?: ?string, drm_certificate_url?: ?string} $data
     * @return array{provider: string, license_server_configured: bool, certificate_url_configured: bool, key_material_configured: bool}
     */
    public function updateConfiguration(array $data, User $actor): array;

    public function issueLicense(Request $request): Response|JsonResponse;
}
