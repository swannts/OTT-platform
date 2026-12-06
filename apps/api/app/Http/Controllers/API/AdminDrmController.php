<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\Setting;
use App\Services\Media\DrmLicenseService;
use App\Services\Media\WidevineFairPlayDrmProvider;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Laravel\Sanctum\PersonalAccessToken;
use Modules\Entertainment\Services\PlaybackEntitlementService;

class AdminDrmController extends Controller
{
    public function updateConfiguration(Request $request, AdminAuditLogger $audit, WidevineFairPlayDrmProvider $drmProvider): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.drm.configure'), 403);

        $data = $request->validate([
            'drm_provider' => ['required', 'string', 'in:none,widevine,fairplay,playready'],
            'drm_license_url' => ['nullable', 'url', 'max:2048'],
            'drm_certificate_url' => ['nullable', 'url', 'max:2048'],
        ]);

        $trimmedUrl = isset($data['drm_license_url']) ? trim($data['drm_license_url']) : '';
        if ($trimmedUrl !== '') {
            try {
                $drmProvider->validateUpstreamUrl($trimmedUrl);
            } catch (InvalidArgumentException $exception) {
                throw ValidationException::withMessages([
                    'drm_license_url' => [$exception->getMessage()],
                ]);
            }
        }

        $trimmedCertUrl = isset($data['drm_certificate_url']) ? trim($data['drm_certificate_url']) : '';
        if ($trimmedCertUrl !== '') {
            try {
                $drmProvider->validateUpstreamUrl($trimmedCertUrl);
            } catch (InvalidArgumentException $exception) {
                throw ValidationException::withMessages([
                    'drm_certificate_url' => [$exception->getMessage()],
                ]);
            }
        }

        $before = [
            'drm_provider' => $drmProvider->resolvedProvider(),
            'drm_license_url_configured' => $drmProvider->resolvedLicenseUrl() !== '',
            'drm_certificate_url_configured' => $drmProvider->resolvedCertificateUrl() !== '',
        ];

        Setting::add('drm_provider', strtolower($data['drm_provider']), 'string');
        Setting::add('drm_license_url', $trimmedUrl, 'string');
        if (array_key_exists('drm_certificate_url', $data)) {
            Setting::add('drm_certificate_url', $trimmedCertUrl, 'string');
        }

        $after = [
            'drm_provider' => $drmProvider->resolvedProvider(),
            'drm_license_url_configured' => $drmProvider->resolvedLicenseUrl() !== '',
            'drm_certificate_url_configured' => $drmProvider->resolvedCertificateUrl() !== '',
        ];

        $audit->record($request->user(), 'media.drm.configured', 'setting', 0, $before, $after);

        return response()->json([
            'data' => [
                'provider' => $drmProvider->resolvedProvider(),
                'license_server_configured' => $drmProvider->resolvedLicenseUrl() !== '',
                'certificate_url_configured' => $drmProvider->resolvedCertificateUrl() !== '',
                'key_material_configured' => filled(config('media.drm_secret')),
            ],
        ]);
    }

    public function issueLicense(
        Request $request,
        DrmLicenseService $drmLicenseService,
        WidevineFairPlayDrmProvider $drmProvider,
        PlaybackEntitlementService $entitlements
    ): Response|JsonResponse {
        if (! $drmProvider->isConfigured()) {
            return response()->json([
                'message' => 'DRM license proxy is not configured.',
            ], 503);
        }

        $user = $request->user();
        if (! $user || (int) $user->status !== 1 || (bool) $user->is_banned) {
            return response()->json(['message' => 'This account is not eligible for playback.'], 403);
        }

        $token = $user->currentAccessToken();
        if (! $token instanceof PersonalAccessToken) {
            return response()->json(['message' => 'A registered playback session is required.'], 401);
        }

        $deviceExists = Device::query()
            ->where('user_id', $user->getKey())
            ->where('sanctum_token_id', $token->getKey())
            ->whereNull('deleted_at')
            ->exists();
        if (! $deviceExists) {
            return response()->json(['message' => 'Device registration is invalid or revoked.'], 403);
        }

        $headerToken = $request->header('X-DRM-Entitlement-Token');
        $hasHeaderToken = is_string($headerToken) && trim($headerToken) !== '';

        $data = $request->validate([
            'entitlement_token' => [$hasHeaderToken ? 'sometimes' : 'required', 'nullable', 'string', 'max:4096'],
            'challenge' => ['sometimes', 'nullable', 'string', 'max:65536'],
        ]);

        $entitlementToken = $hasHeaderToken
            ? trim($headerToken)
            : trim((string) ($data['entitlement_token'] ?? ''));

        if ($entitlementToken === '' || strlen($entitlementToken) > 4096) {
            return response()->json(['message' => 'A valid DRM entitlement token is required.'], 422);
        }

        $rawContentType = strtolower(trim(explode(';', (string) $request->header('Content-Type', ''))[0]));
        $hasChallengeInput = array_key_exists('challenge', $data) && is_string($data['challenge']) && $data['challenge'] !== '';

        if ($hasChallengeInput) {
            $challengePayload = $data['challenge'];
            if (strlen($challengePayload) > 65536) {
                return response()->json(['message' => 'DRM challenge exceeds the maximum allowed size.'], 422);
            }
        } else {
            if ($rawContentType !== 'application/octet-stream') {
                return response()->json(['message' => 'A non-empty DRM challenge is required.'], 422);
            }
            $challengePayload = (string) $request->getContent();
            if ($challengePayload === '') {
                return response()->json(['message' => 'A non-empty DRM challenge is required.'], 422);
            }
            if (strlen($challengePayload) > 65536) {
                return response()->json(['message' => 'DRM challenge exceeds the maximum allowed size.'], 422);
            }
        }

        $claims = $drmLicenseService->verifyEntitlementToken($entitlementToken);
        if ($claims === null) {
            return response()->json(['message' => 'Invalid or expired DRM entitlement token.'], 403);
        }

        if ((string) ($claims['sub'] ?? '') !== (string) $user->getKey()) {
            return response()->json(['message' => 'DRM entitlement token does not match the authenticated user.'], 403);
        }

        if (strtolower((string) ($claims['provider'] ?? '')) !== $drmProvider->resolvedProvider()) {
            return response()->json(['message' => 'DRM entitlement token provider does not match the active configuration.'], 403);
        }

        $sessionId = (string) ($claims['session_id'] ?? '');
        $contentType = (string) ($claims['content_type'] ?? '');
        $contentId = (string) ($claims['content_id'] ?? '');
        if ($sessionId === '' || $contentType === '' || $contentId === '') {
            return response()->json(['message' => 'DRM entitlement token is missing playback session claims.'], 403);
        }

        $session = DB::table('playback_sessions')
            ->where('session_id', $sessionId)
            ->where('user_id', $user->getKey())
            ->where('device_token_id', $token->getKey())
            ->whereNull('ended_at')
            ->where('expires_at', '>', now('UTC'))
            ->first();

        if (! $session) {
            return response()->json(['message' => 'Playback session has expired or was revoked.'], 403);
        }

        if ((string) $session->content_type !== $contentType || (string) $session->content_id !== $contentId) {
            return response()->json(['message' => 'DRM entitlement token does not match the active playback session.'], 403);
        }

        try {
            $entitlements->authorize($user, $contentId, $contentType, (int) $session->profile_id, $request);
        } catch (AuthorizationException $exception) {
            return response()->json(['message' => $exception->getMessage()], 403);
        }

        $forwardHeaders = [];
        if (! $hasChallengeInput && $rawContentType === 'application/octet-stream') {
            $forwardHeaders['Content-Type'] = 'application/octet-stream';
        }

        $result = $drmProvider->forwardLicenseRequest($claims, $challengePayload, $forwardHeaders);

        return response($result['body'], $result['status'], [
            'Content-Type' => $result['content_type'],
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
