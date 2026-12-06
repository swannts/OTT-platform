<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\MediaAsset;
use App\Services\Media\BunnyStreamProvider;
use App\Services\Media\MediaProviderManager;
use App\Services\Media\S3MediaProvider;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminMediaStorageController extends Controller
{
    public function completeMultipartUpload(
        Request $request,
        MediaAsset $asset,
        MediaProviderManager $providers,
        AdminAuditLogger $audit
    ): JsonResponse {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.upload'), 403);

        $data = $request->validate([
            'provider' => ['sometimes', 'string', 'in:s3,r2'],
            'upload_id' => ['required', 'string', 'max:512'],
            'parts' => ['required', 'array', 'min:1', 'max:1000'],
            'parts.*.part_number' => ['required', 'integer', 'min:1', 'max:10000'],
            'parts.*.etag' => ['required', 'string', 'max:256'],
        ]);

        $providerKey = $data['provider'] ?? (in_array($asset->processing_provider, ['s3', 'r2'], true) ? $asset->processing_provider : 's3');
        $provider = $providers->for($providerKey);
        abort_unless($provider instanceof S3MediaProvider, 422, 'Multipart completion is only supported for S3/R2 storage providers.');

        $result = $provider->completeMultipartUpload($asset, $data['upload_id'], $data['parts']);
        $asset->forceFill([
            'status' => 'uploaded',
            'processing_provider' => $providerKey,
            'source_path' => $result['key'],
        ])->save();

        $audit->record($request->user(), 'media.multipart.completed', MediaAsset::class, $asset->id, null, [
            'provider' => $providerKey,
            'key' => $result['key'],
            'etag' => $result['etag'],
        ]);

        return response()->json(['data' => $result]);
    }

    public function abortMultipartUpload(
        Request $request,
        MediaAsset $asset,
        MediaProviderManager $providers,
        AdminAuditLogger $audit
    ): JsonResponse {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.upload'), 403);

        $data = $request->validate([
            'provider' => ['sometimes', 'string', 'in:s3,r2'],
            'upload_id' => ['required', 'string', 'max:512'],
        ]);

        $providerKey = $data['provider'] ?? (in_array($asset->processing_provider, ['s3', 'r2'], true) ? $asset->processing_provider : 's3');
        $provider = $providers->for($providerKey);
        abort_unless($provider instanceof S3MediaProvider, 422, 'Multipart abort is only supported for S3/R2 storage providers.');

        $provider->abortMultipartUpload($asset, $data['upload_id']);

        $audit->record($request->user(), 'media.multipart.aborted', MediaAsset::class, $asset->id, null, [
            'provider' => $providerKey,
            'upload_id' => $data['upload_id'],
        ]);

        return response()->json(['data' => ['aborted' => true]]);
    }

    public function probeProvider(Request $request, BunnyStreamProvider $bunny): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.view'), 403);

        return response()->json([
            'data' => [
                'provider' => 'bunny',
                'probe' => $bunny->probeConnection(),
            ],
        ]);
    }
}
