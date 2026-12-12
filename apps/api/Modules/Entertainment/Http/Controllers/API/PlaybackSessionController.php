<?php

namespace Modules\Entertainment\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Support\Playback\PlaybackDiagnosticRecorder;
use App\Models\MediaAsset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Modules\Entertainment\Http\Requests\API\PlaybackDetailsRequest;
use Modules\Entertainment\Models\Entertainment;
use Modules\Entertainment\Services\PlaybackAuthorizationAction;
use Modules\Entertainment\Services\PlaybackEntitlementService;
use Modules\Entertainment\Services\PlaybackMediaUrlService;
use Modules\Entertainment\Services\PlaybackSessionService;
use Modules\Episode\Models\Episode;
use Modules\Video\Models\Video;

class PlaybackSessionController extends Controller
{
    public function playbackDetails(PlaybackDetailsRequest $request, PlaybackAuthorizationAction $action)
    {
        $result = $action->execute($request, $request->validated());
        if (! $result['ok']) {
            return ApiResponse::error($result['message'], $result['status']);
        }

        return ApiResponse::success($result['data'], $result['message'], 200);
    }

    public function heartbeatPlayback(Request $request, string $sessionId, PlaybackSessionService $sessions, PlaybackMediaUrlService $mediaUrls, PlaybackEntitlementService $entitlements)
    {
        $token = $request->user()->currentAccessToken();
        if (!$token instanceof PersonalAccessToken) {
            return ApiResponse::error('A registered playback session is required.', 401);
        }
        $session = DB::table('playback_sessions')
            ->where('session_id', $sessionId)
            ->where('user_id', $request->user()->id)
            ->where('device_token_id', $token->getKey())
            ->whereNull('ended_at')
            ->where('expires_at', '>', now())
            ->first();
        if (!$session) {
            return ApiResponse::error('Playback session has expired or was revoked.', 403);
        }
        try {
            $entitlements->authorize(
                $request->user(),
                (string) $session->content_id,
                (string) $session->content_type,
                (int) $session->profile_id,
                $request
            );
        } catch (\Illuminate\Auth\Access\AuthorizationException $exception) {
            return ApiResponse::error($exception->getMessage(), 403);
        }
        $model = match ($session->content_type) {
            'movie', 'tvshow' => Entertainment::class,
            'episode' => Episode::class,
            'video' => Video::class,
            default => null,
        };
        $content = $model ? $model::query()->whereKey($session->content_id)->first() : null;
        $assetId = $content?->media_asset_id;
        $asset = $assetId ? MediaAsset::query()->find($assetId) : null;
        if ($asset?->processing_provider === 'bunny' && $entitlements->maximumVideoQuality($request->user()) !== null) {
            return ApiResponse::error('This provider configuration cannot securely enforce the current plan video quality limit.', 503);
        }
        try {
            $expiresAt = $sessions->heartbeat($request->user(), $token, $sessionId);
        } catch (\Illuminate\Auth\Access\AuthorizationException $exception) {
            return ApiResponse::error($exception->getMessage(), 403);
        }
        $response = ['expires_at' => $expiresAt];
        if ($assetId) {
            if ($asset?->processing_provider === 'bunny') {
                try {
                    $authorization = app(\App\Services\Media\BunnyStreamProvider::class)->authorizePlayback(
                        $asset, (int) app(\App\Services\Integrations\IntegrationSettingsService::class)->bunny('playback_token_ttl')
                    );
                    $response['media_url'] = $authorization['manifest_url'];
                    $response['media_url_expires_at'] = $authorization['expires_at'];
                } catch (\Throwable $exception) {
                    \Illuminate\Support\Facades\Log::warning('Bunny playback token renewal failed.', ['media_asset_id' => $asset->id, 'exception' => $exception::class]);
                    return ApiResponse::error('Protected playback could not be renewed.', 503);
                }
            } else {
                $requestedFormat = strtolower(trim((string) $request->input('format', 'hls'))) === 'dash' ? 'dash' : 'hls';
                $requiresDrm = $content !== null && app(PlaybackAuthorizationAction::class)->requiresCommercialDrm($content, $asset);
                $drmManifest = null;
                if ($requiresDrm) {
                    $drmService = app(\App\Services\Media\DrmLicenseService::class);
                    if (! $drmService->isConfigured()) {
                        return ApiResponse::error('Commercial DRM is required for this title but is not configured.', 503);
                    }
                    $drmMetadata = $asset?->metadata['drm'] ?? null;
                    $expectedManifest = $requestedFormat === 'dash' ? 'drm_manifest.mpd' : 'drm_master.m3u8';
                    $manifestKey = $requestedFormat === 'dash' ? 'dash_manifest' : 'manifest';
                    if (! is_array($drmMetadata) || ($drmMetadata['protected'] ?? false) !== true || ($drmMetadata[$manifestKey] ?? null) !== $expectedManifest) {
                        return ApiResponse::error('Commercial DRM packaging is unavailable for this title.', 503);
                    }
                    $drmManifest = $drmMetadata[$manifestKey];
                }
                $defaultManifest = $requestedFormat === 'dash' ? 'manifest.mpd' : 'master.m3u8';
                $response['media_url'] = $mediaUrls->sign((int) $assetId, $drmManifest ?: $defaultManifest, $sessionId, 110, $entitlements->maximumVideoQuality($request->user()));
            }
        }
        return ApiResponse::success($response, 'Playback session refreshed.', 200);
    }

    public function endPlayback(Request $request, string $sessionId, PlaybackSessionService $sessions, PlaybackDiagnosticRecorder $diagnostics)
    {
        $token = $request->user()->currentAccessToken();
        if (!$token instanceof PersonalAccessToken) {
            return ApiResponse::error('A registered playback session is required.', 401);
        }
        try {
            DB::transaction(function () use ($request, $token, $sessionId, $sessions, $diagnostics) {
                $ended = $sessions->end($request->user(), $token, $sessionId);
                if ($ended !== null) {
                    $diagnostics->record($request->user(), 'playback.session_ended', $ended['content_type'], $ended['content_id'], $sessionId);
                }

                return $ended;
            }, 3);
        } catch (\Illuminate\Auth\Access\AuthorizationException $exception) {
            return ApiResponse::error($exception->getMessage(), 403);
        }
        return ApiResponse::success(null, 'Playback session ended.', 200);
    }
}
