<?php

namespace App\Services\Media;

use App\Contracts\Repositories\DrmRepositoryInterface;
use App\Contracts\Services\DrmConfigurationServiceInterface;
use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Laravel\Sanctum\PersonalAccessToken;
use Modules\Entertainment\Services\PlaybackEntitlementService;

final class DrmConfigurationService implements DrmConfigurationServiceInterface
{
    public function __construct(
        private readonly DrmRepositoryInterface $repository,
        private readonly WidevineFairPlayDrmProvider $drmProvider,
        private readonly DrmLicenseService $drmLicenseService,
        private readonly PlaybackEntitlementService $entitlements,
        private readonly AdminAuditLogger $audit,
    ) {}

    public function updateConfiguration(array $data, User $actor): array
    {
        $trimmedUrl = isset($data['drm_license_url']) ? trim((string) $data['drm_license_url']) : '';
        if ($trimmedUrl !== '') {
            try {
                $this->drmProvider->validateUpstreamUrl($trimmedUrl);
            } catch (InvalidArgumentException $exception) {
                throw ValidationException::withMessages([
                    'drm_license_url' => [$exception->getMessage()],
                ]);
            }
        }

        $trimmedCertUrl = isset($data['drm_certificate_url']) ? trim((string) $data['drm_certificate_url']) : '';
        if ($trimmedCertUrl !== '') {
            try {
                $this->drmProvider->validateUpstreamUrl($trimmedCertUrl);
            } catch (InvalidArgumentException $exception) {
                throw ValidationException::withMessages([
                    'drm_certificate_url' => [$exception->getMessage()],
                ]);
            }
        }

        $before = [
            'drm_provider' => $this->drmProvider->resolvedProvider(),
            'drm_license_url_configured' => $this->drmProvider->resolvedLicenseUrl() !== '',
            'drm_certificate_url_configured' => $this->drmProvider->resolvedCertificateUrl() !== '',
        ];

        $this->repository->saveSetting('drm_provider', strtolower($data['drm_provider']));
        $this->repository->saveSetting('drm_license_url', $trimmedUrl);
        if (array_key_exists('drm_certificate_url', $data)) {
            $this->repository->saveSetting('drm_certificate_url', $trimmedCertUrl);
        }

        $after = [
            'drm_provider' => $this->drmProvider->resolvedProvider(),
            'drm_license_url_configured' => $this->drmProvider->resolvedLicenseUrl() !== '',
            'drm_certificate_url_configured' => $this->drmProvider->resolvedCertificateUrl() !== '',
        ];

        $this->audit->record($actor, 'media.drm.configured', 'setting', 0, $before, $after);

        return [
            'provider' => $this->drmProvider->resolvedProvider(),
            'license_server_configured' => $this->drmProvider->resolvedLicenseUrl() !== '',
            'certificate_url_configured' => $this->drmProvider->resolvedCertificateUrl() !== '',
            'key_material_configured' => filled(config('media.drm_secret')),
        ];
    }

    public function issueLicense(Request $request): Response|JsonResponse
    {
        if (! $this->drmProvider->isConfigured()) {
            return response()->json(['message' => 'DRM license proxy is not configured.'], 503);
        }

        $user = $request->user();
        if (! $user || (int) $user->status !== 1 || (bool) $user->is_banned) {
            return response()->json(['message' => 'This account is not eligible for playback.'], 403);
        }

        $token = $user->currentAccessToken();
        if (! $token instanceof PersonalAccessToken) {
            return response()->json(['message' => 'A registered playback session is required.'], 401);
        }

        if (! $this->repository->hasActiveDevice($user->getKey(), $token->getKey())) {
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

        $claims = $this->drmLicenseService->verifyEntitlementToken($entitlementToken);
        if ($claims === null) {
            return response()->json(['message' => 'Invalid or expired DRM entitlement token.'], 403);
        }

        if ((string) ($claims['sub'] ?? '') !== (string) $user->getKey()) {
            return response()->json(['message' => 'DRM entitlement token does not match the authenticated user.'], 403);
        }

        if (strtolower((string) ($claims['provider'] ?? '')) !== $this->drmProvider->resolvedProvider()) {
            return response()->json(['message' => 'DRM entitlement token provider does not match the active configuration.'], 403);
        }

        $sessionId = (string) ($claims['session_id'] ?? '');
        $contentType = (string) ($claims['content_type'] ?? '');
        $contentId = (string) ($claims['content_id'] ?? '');
        if ($sessionId === '' || $contentType === '' || $contentId === '') {
            return response()->json(['message' => 'DRM entitlement token is missing playback session claims.'], 403);
        }

        $session = $this->repository->findActivePlaybackSession($sessionId, $user->getKey(), $token->getKey());
        if (! $session) {
            return response()->json(['message' => 'Playback session has expired or was revoked.'], 403);
        }

        if ((string) $session->content_type !== $contentType || (string) $session->content_id !== $contentId) {
            return response()->json(['message' => 'DRM entitlement token does not match the active playback session.'], 403);
        }

        try {
            $this->entitlements->authorize($user, $contentId, $contentType, (int) $session->profile_id, $request);
        } catch (AuthorizationException $exception) {
            return response()->json(['message' => $exception->getMessage()], 403);
        }

        $forwardHeaders = [];
        if (! $hasChallengeInput && $rawContentType === 'application/octet-stream') {
            $forwardHeaders['Content-Type'] = 'application/octet-stream';
        }

        $result = $this->drmProvider->forwardLicenseRequest($claims, $challengePayload, $forwardHeaders);

        return response($result['body'], $result['status'], [
            'Content-Type' => $result['content_type'],
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
