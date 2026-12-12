<?php

namespace Modules\Entertainment\Services;

use App\Models\MediaAsset;
use App\Services\Media\DrmLicenseService;
use App\Services\Media\MediaReadinessService;
use App\Support\Playback\PlaybackDiagnosticRecorder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\PersonalAccessToken;

class PlaybackAuthorizationAction
{
    public function __construct(
        private readonly PlaybackEntitlementService $entitlements,
        private readonly PlaybackSessionService $sessions,
        private readonly PlaybackMediaUrlService $mediaUrls,
        private readonly MediaReadinessService $mediaReadiness,
        private readonly PlaybackDiagnosticRecorder $diagnostics,
        private readonly ContentMediaMetadataService $mediaMetadata,
        private readonly DrmLicenseService $drm,
    ) {}

    /**
     * @param  array{id: string, type: string, profile_id: int|string}  $validated
     * @return array{ok: true, data: array<string, mixed>, message: string}|array{ok: false, message: string, status: int}
     */
    public function execute(Request $request, array $validated): array
    {
        $user = $request->user();
        $type = $validated['type'];
        $profileId = (int) $validated['profile_id'];

        try {
            $result = $this->entitlements->authorize($user, $validated['id'], $type, $profileId, $request);
        } catch (AuthorizationException $exception) {
            $this->diagnostics->record($user, 'playback.authorization_denied', $type, $validated['id']);
            Log::notice('Customer playback authorization denied.', [
                'user_id' => $user->id,
                'content_id' => $validated['id'],
                'content_type' => $type,
                'profile_id' => $profileId,
                'reason' => $exception->getMessage(),
            ]);

            return ['ok' => false, 'message' => $exception->getMessage(), 'status' => 403];
        }

        $content = $result['content'];
        $assetState = $this->mediaMetadata->resolveReadyMediaAsset($content, $this->mediaReadiness);
        if ($content->media_asset_id && ! $assetState['ready']) {
            $this->diagnostics->record($user, 'playback.media_not_ready', $type, (string) $content->id);

            return ['ok' => false, 'message' => 'The linked media asset is not ready for protected playback.', 'status' => 503];
        }
        if (! $content->media_asset_id && ! in_array(strtolower((string) ($content->movie_access ?? $content->access ?? 'free')), ['', 'free'], true)) {
            return ['ok' => false, 'message' => 'Protected playback requires a private, signed media asset.', 'status' => 503];
        }

        $mediaAsset = $assetState['asset'];
        $requestedFormat = strtolower(trim((string) $request->input('format', 'hls'))) === 'dash' ? 'dash' : 'hls';
        $requiresDrm = $this->requiresCommercialDrm($content, $mediaAsset);
        $drmManifest = null;
        if ($requiresDrm) {
            if (! $this->drm->isConfigured()) {
                return ['ok' => false, 'message' => 'Commercial DRM is required for this title but is not configured.', 'status' => 503];
            }
            // License metadata must never accompany an unencrypted manifest.
            // Provider packaging must record protected manifest provenance first.
            $drmMetadata = $mediaAsset?->metadata['drm'] ?? null;
            $expectedManifest = $requestedFormat === 'dash' ? 'drm_manifest.mpd' : 'drm_master.m3u8';
            $manifestKey = $requestedFormat === 'dash' ? 'dash_manifest' : 'manifest';
            if (! is_array($drmMetadata) || ($drmMetadata['protected'] ?? false) !== true
                || ($drmMetadata[$manifestKey] ?? null) !== $expectedManifest) {
                return ['ok' => false, 'message' => 'Commercial DRM packaging is unavailable for this title.', 'status' => 503];
            }
            $drmManifest = $drmMetadata[$manifestKey];
        }
        $maximumQuality = $this->entitlements->maximumVideoQuality($user);
        $bunnyAuthorization = null;
        if ($mediaAsset?->processing_provider === 'bunny') {
            try {
                $bunnyProvider = app(\App\Services\Media\BunnyStreamProvider::class);
                $ttl = (int) app(\App\Services\Integrations\IntegrationSettingsService::class)->bunny('playback_token_ttl');
                if ($maximumQuality !== null) {
                    $bunnyProvider->authorizeFilteredMasterPlaylist($mediaAsset, $maximumQuality, $ttl);
                } else {
                    $bunnyAuthorization = $bunnyProvider->authorizePlayback($mediaAsset, $ttl);
                }
            } catch (\Throwable $exception) {
                \Illuminate\Support\Facades\Log::warning('Bunny customer playback authorization failed.', [
                    'media_asset_id' => $mediaAsset->id,
                    'maximum_quality' => $maximumQuality,
                    'exception' => $exception::class,
                ]);

                return ['ok' => false, 'message' => 'Protected playback is not configured or quality-eligible for this title.', 'status' => 503];
            }
        }
        $qualityRows = $this->mediaMetadata->streamMappingsFor($type, $content->id);
        $qualities = $this->mediaMetadata->formatPlaybackQualities($content, $type, $qualityRows);

        if (! $mediaAsset && empty($qualities[0]['url'])) {
            return ['ok' => false, 'message' => 'Playback is not configured for this title.', 'status' => 404];
        }

        $token = $user->currentAccessToken();
        if (! $token instanceof PersonalAccessToken) {
            return ['ok' => false, 'message' => 'A registered playback session is required.', 'status' => 401];
        }

        $authoritativeMediaVersion = $mediaAsset ? 'asset:'.$mediaAsset->id : 'v1';

        try {
            $session = $this->sessions->start(
                $user,
                $token,
                (int) $result['profile']->id,
                (string) $content->id,
                $type,
                $authoritativeMediaVersion
            );
        } catch (AuthorizationException $exception) {
            return ['ok' => false, 'message' => $exception->getMessage(), 'status' => 403];
        }

        $this->diagnostics->record($user, 'playback.session_started', $type, (string) $content->id, $session['session_id']);

        if ($mediaAsset) {
            $urlType = 'HLS';
            if ($mediaAsset->processing_provider === 'bunny') {
                $manifestUrl = $maximumQuality !== null
                    ? URL::temporarySignedRoute('playback.bunny-manifest', now()->addSeconds(110), [
                        'assetId' => $mediaAsset->id,
                        'sessionId' => $session['session_id'],
                    ])
                    : $bunnyAuthorization['manifest_url'];
            } else {
                $defaultManifest = $requestedFormat === 'dash' ? 'manifest.mpd' : 'master.m3u8';
                $urlType = $requestedFormat === 'dash' ? 'DASH' : 'HLS';
                $manifestUrl = $this->mediaUrls->sign((int) $mediaAsset->id, $drmManifest ?? $defaultManifest, $session['session_id'], 110, $maximumQuality);
            }
            $qualities = [[
                'quality' => 'Auto',
                'url_type' => $urlType,
                'url' => $manifestUrl,
            ]];
            $session['media_url'] = $manifestUrl;
        }

        Log::info('Customer playback session started.', [
            'user_id' => $user->id,
            'playback_session_id' => $session['session_id'],
            'content_id' => (string) $content->id,
            'content_type' => $type,
            'profile_id' => (int) $result['profile']->id,
        ]);

        $drmPayload = $requiresDrm
            ? $this->drm->licenseForPlayback($user, $type, (string) $content->id, $session['session_id'])
            : [
                'enabled' => false,
                'provider' => null,
                'license_url' => null,
                'certificate_url' => null,
                'drm_systems' => [
                    'widevine' => false,
                    'fairplay' => false,
                    'playready' => false,
                ],
            ];

        if (! empty($result['pay_per_view_id'])
            && ! $this->entitlements->startPpvPlayback(
                $user,
                (string) $content->id,
                array_values(array_unique([$type, (string) $content->type])),
                (int) $result['pay_per_view_id']
            )) {
            $this->sessions->end($user, $token, $session['session_id']);

            return ['ok' => false, 'message' => 'The rental access window expired before playback could start.', 'status' => 403];
        }

        return [
            'ok' => true,
            'data' => [
                'content_id' => $content->id,
                'content_type' => $type,
                'profile_id' => $result['profile']->id,
                'media_version' => $session['media_version'] ?? $authoritativeMediaVersion,
                'playback_session' => $session,
                'video_qualities' => $qualities,
                'drm' => $drmPayload,
            ],
            'message' => 'Playback authorized.',
        ];
    }

    public function requiresCommercialDrm(object $content, ?MediaAsset $mediaAsset): bool
    {
        if ($mediaAsset?->drm_required === true || filter_var($content->drm_required ?? false, FILTER_VALIDATE_BOOLEAN) === true) {
            return true;
        }

        if (! $this->drm->isConfigured()) {
            return false;
        }

        $policy = strtolower(trim((string) config('media.drm_policy', 'paid_only')));
        if ($policy === 'always') {
            return true;
        }

        if ($policy === 'paid_only') {
            $access = strtolower(trim((string) ($content->movie_access ?? $content->access ?? 'free')));

            return in_array($access, ['paid', 'premium', 'subscription', 'pay-per-view', 'unlock'], true);
        }

        return false;
    }
}
