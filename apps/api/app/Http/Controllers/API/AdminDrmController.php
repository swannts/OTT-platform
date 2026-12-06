<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\Media\DrmLicenseService;
use App\Services\Media\WidevineFairPlayDrmProvider;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class AdminDrmController extends Controller
{
    public function updateConfiguration(Request $request, AdminAuditLogger $audit, WidevineFairPlayDrmProvider $drmProvider): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.drm.configure'), 403);

        $data = $request->validate([
            'drm_provider' => ['required', 'string', 'in:none,widevine,fairplay,playready'],
            'drm_license_url' => ['nullable', 'url', 'max:2048'],
        ]);

        $before = [
            'drm_provider' => $drmProvider->resolvedProvider(),
            'drm_license_url_configured' => $drmProvider->resolvedLicenseUrl() !== '',
        ];

        Setting::add('drm_provider', strtolower($data['drm_provider']), 'string');
        Setting::add('drm_license_url', isset($data['drm_license_url']) ? trim($data['drm_license_url']) : '', 'string');

        $after = [
            'drm_provider' => $drmProvider->resolvedProvider(),
            'drm_license_url_configured' => $drmProvider->resolvedLicenseUrl() !== '',
        ];

        $audit->record($request->user(), 'media.drm.configured', 'setting', 0, $before, $after);

        return response()->json([
            'data' => [
                'provider' => $drmProvider->resolvedProvider(),
                'license_server_configured' => $drmProvider->resolvedLicenseUrl() !== '',
                'key_material_configured' => filled(config('media.drm_secret')),
            ],
        ]);
    }

    public function issueLicense(
        Request $request,
        DrmLicenseService $drmLicenseService,
        WidevineFairPlayDrmProvider $drmProvider
    ): Response|JsonResponse {
        $licenseUrl = $drmProvider->resolvedLicenseUrl();
        $secret = trim((string) config('media.drm_secret', ''));
        if ($licenseUrl === '' || $secret === '') {
            return response()->json([
                'message' => 'DRM license proxy is not configured.',
            ], 503);
        }

        $data = $request->validate([
            'entitlement_token' => ['required', 'string', 'max:4096'],
            'challenge' => ['sometimes', 'nullable', 'string'],
        ]);

        $claims = $drmLicenseService->verifyEntitlementToken($data['entitlement_token']);
        if ($claims === null) {
            return response()->json(['message' => 'Invalid or expired DRM entitlement token.'], 403);
        }

        $user = $request->user();
        if ($user && (string) ($claims['sub'] ?? '') !== (string) $user->getKey()) {
            return response()->json(['message' => 'DRM entitlement token does not match the authenticated user.'], 403);
        }

        $challengePayload = (string) ($data['challenge'] ?? $request->getContent());
        $forwardHeaders = [];
        if ($request->hasHeader('Content-Type') && ! isset($data['challenge'])) {
            $forwardHeaders['Content-Type'] = (string) $request->header('Content-Type');
        }

        $result = $drmProvider->forwardLicenseRequest($claims, $challengePayload, $forwardHeaders);

        return response($result['body'], $result['status'], [
            'Content-Type' => $result['content_type'],
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
