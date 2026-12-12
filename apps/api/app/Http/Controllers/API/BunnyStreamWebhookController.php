<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\API\Webhooks\BunnyStreamWebhookRequest;
use App\Models\MediaAsset;
use App\Services\Media\BunnyMediaSynchronizationService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class BunnyStreamWebhookController extends Controller
{
    public function __invoke(BunnyStreamWebhookRequest $request, BunnyMediaSynchronizationService $sync): JsonResponse
    {
        $raw = $request->getContent();
        $settings = app(\App\Services\Integrations\IntegrationSettingsService::class);
        $secret = (string) ($settings->bunny('webhook_secret') ?: $settings->bunny('read_only_api_key'));
        abort_if($secret === '', 503, 'Bunny webhook verification is not configured.');
        abort_unless(
            $request->header('X-BunnyStream-Signature-Version') === 'v1'
            && $request->header('X-BunnyStream-Signature-Algorithm') === 'hmac-sha256',
            401
        );
        $signature = strtolower((string) $request->header('X-BunnyStream-Signature'));
        abort_unless(
            preg_match('/^[a-f0-9]{64}$/', $signature) === 1
            && hash_equals(hash_hmac('sha256', $raw, $secret), $signature),
            401
        );
        $event = json_decode($raw, true);
        abort_unless(
            is_array($event)
            && ($event['IsLiveStreamWebhook'] ?? null) === false
            && (string) ($event['VideoLibraryId'] ?? '') === (string) app(\App\Services\Integrations\IntegrationSettingsService::class)->bunny('library_id')
            && filled($event['VideoGuid'] ?? null)
            && filled($event['EventId'] ?? null)
            && is_numeric($event['Status'] ?? null),
            422
        );

        try {
            DB::table('media_provider_webhook_events')->insert([
                'provider' => 'bunny',
                'event_id' => (string) $event['EventId'],
                'provider_video_id' => (string) $event['VideoGuid'],
                'provider_timestamp' => $event['Timestamp'] ?? null,
                'outcome' => 'received',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (QueryException $exception) {
            if (($exception->errorInfo[1] ?? null) !== 1062) {
                throw $exception;
            }

            return response()->json(['received' => true, 'duplicate' => true]);
        }

        $asset = MediaAsset::query()
            ->where('processing_provider', 'bunny')
            ->where('provider_library_id', (string) $event['VideoLibraryId'])
            ->where('provider_video_id', (string) $event['VideoGuid'])
            ->first();

        if (! $asset) {
            DB::table('media_provider_webhook_events')
                ->where('provider', 'bunny')
                ->where('event_id', $event['EventId'])
                ->update(['outcome' => 'unmatched', 'updated_at' => now()]);

            return response()->json(['received' => true, 'matched' => false]);
        }

        try {
            $sync->synchronize($asset, isset($event['Timestamp']) ? (string) $event['Timestamp'] : null);
            DB::table('media_provider_webhook_events')
                ->where('provider', 'bunny')
                ->where('event_id', $event['EventId'])
                ->update(['outcome' => 'synchronized', 'updated_at' => now()]);
        } catch (\Throwable $exception) {
            DB::table('media_provider_webhook_events')
                ->where('provider', 'bunny')
                ->where('event_id', $event['EventId'])
                ->update(['outcome' => 'retry', 'updated_at' => now()]);
            Log::warning('Bunny Stream webhook state could not be synchronized.', [
                'event_id' => (string) $event['EventId'],
                'media_asset_id' => $asset->id,
                'exception' => $exception::class,
            ]);

            return response()->json(['received' => true, 'synchronization' => 'pending'], 503);
        }

        return response()->json(['received' => true]);
    }
}
