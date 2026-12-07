<?php

namespace App\Services\Media;

use App\Models\MediaAsset;
use App\Services\Media\Contracts\MediaProvider;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use RuntimeException;

final class S3MediaProvider implements MediaProvider
{
    private string $driverKey = 's3';

    public function withDriverKey(string $key): self
    {
        $clone = clone $this;
        $clone->driverKey = $key === 'r2' ? 'r2' : 's3';

        return $clone;
    }

    public function key(): string
    {
        return $this->driverKey;
    }

    public function capabilities(): array
    {
        return [
            'video_creation' => true,
            'resumable_upload_authorization' => true,
            'processing_status' => false,
            'metadata_and_renditions' => false,
            'thumbnail_authorization' => false,
            'playback_authorization' => true,
            'uncompleted_video_deletion' => true,
            'audio_track_mutation' => false,
            'subtitle_track_mutation' => false,
            'processing_retry' => false,
            'processing_cancellation' => false,
            'storage_analytics' => false,
            'connection_probe' => false,
            'commercial_drm' => false,
        ];
    }

    public function createVideo(MediaAsset $asset): array
    {
        $bucket = $this->bucket();
        $objectKey = $this->objectKey($asset);
        $result = $this->client()->createMultipartUpload([
            'Bucket' => $bucket,
            'Key' => $objectKey,
            'ContentType' => $asset->mime_type ?: 'application/octet-stream',
        ]);

        $uploadId = (string) ($result['UploadId'] ?? '');
        if ($uploadId === '') {
            throw new RuntimeException('S3 did not return a multipart UploadId.');
        }

        return [
            'upload_id' => $uploadId,
            'key' => $objectKey,
            'bucket' => $bucket,
        ];
    }

    public function authorizeUpload(MediaAsset $asset, int $partCount = 1): array
    {
        $bucket = $this->bucket();
        $objectKey = $this->objectKey($asset);
        $uploadId = (string) ($asset->provider_video_id ?: data_get($asset->provider_metadata, 'upload_id', ''));
        if ($uploadId === '') {
            $created = $this->createVideo($asset);
            $uploadId = $created['upload_id'];
            $objectKey = $created['key'];
        }

        $count = max(1, min($partCount, 100));
        $expiry = '+'.max(300, min((int) config('media_providers.s3.upload_expiry_seconds', 3600), 86400)).' seconds';
        $client = $this->client();
        $parts = [];

        for ($partNumber = 1; $partNumber <= $count; $partNumber++) {
            $command = $client->getCommand('UploadPart', [
                'Bucket' => $bucket,
                'Key' => $objectKey,
                'UploadId' => $uploadId,
                'PartNumber' => $partNumber,
            ]);
            $request = $client->createPresignedRequest($command, $expiry);
            $parts[] = [
                'part_number' => $partNumber,
                'url' => (string) $request->getUri(),
            ];
        }

        return [
            'provider' => $this->driverKey,
            'bucket' => $bucket,
            'key' => $objectKey,
            'upload_id' => $uploadId,
            'parts' => $parts,
        ];
    }

    /**
     * @param  list<array{part_number: int, etag: string}>  $parts
     * @return array<string, mixed>
     */
    public function completeMultipartUpload(MediaAsset $asset, string $uploadId, array $parts): array
    {
        $bucket = $this->bucket();
        $objectKey = $this->objectKey($asset);
        $formattedParts = array_map(static fn (array $part): array => [
            'PartNumber' => (int) $part['part_number'],
            'ETag' => (string) $part['etag'],
        ], $parts);

        usort($formattedParts, static fn (array $a, array $b): int => $a['PartNumber'] <=> $b['PartNumber']);
        $seen = [];
        foreach ($formattedParts as $part) {
            if ($part['PartNumber'] < 1 || isset($seen[$part['PartNumber']])) {
                throw new RuntimeException('Multipart completion requires unique positive part numbers.');
            }
            $seen[$part['PartNumber']] = true;
        }

        $result = $this->client()->completeMultipartUpload([
            'Bucket' => $bucket,
            'Key' => $objectKey,
            'UploadId' => $uploadId,
            'MultipartUpload' => ['Parts' => $formattedParts],
        ]);

        return [
            'bucket' => $bucket,
            'key' => $objectKey,
            'etag' => (string) ($result['ETag'] ?? ''),
            'location' => (string) ($result['Location'] ?? ''),
        ];
    }

    public function abortMultipartUpload(MediaAsset $asset, string $uploadId): void
    {
        try {
            $this->client()->abortMultipartUpload([
                'Bucket' => $this->bucket(),
                'Key' => $this->objectKey($asset),
                'UploadId' => $uploadId,
            ]);
        } catch (S3Exception $exception) {
            if (! $this->isNotFoundException($exception, 'NoSuchUpload')) {
                throw $exception;
            }
        }
    }

    public function getVideo(MediaAsset $asset): array
    {
        $verified = $this->verifyCompletedObject($asset);

        return [
            'bucket' => $this->bucket(),
            'key' => $this->objectKey($asset),
            ...$verified,
        ];
    }

    /**
     * @return array{content_length: int, etag: string, content_type: string, checksum_sha256: string, checksum_type: string}
     */
    public function verifyCompletedObject(MediaAsset $asset): array
    {
        try {
            $head = $this->client()->headObject([
                'Bucket' => $this->bucket(),
                'Key' => $this->objectKey($asset),
                'ChecksumMode' => 'ENABLED',
            ]);
        } catch (S3Exception $exception) {
            if ($this->isNotFoundException($exception, 'NoSuchKey')) {
                throw new RuntimeException('Uploaded object was not found in object storage.', 0, $exception);
            }
            throw $exception;
        }

        return [
            'content_length' => (int) ($head['ContentLength'] ?? 0),
            'etag' => (string) ($head['ETag'] ?? ''),
            'content_type' => (string) ($head['ContentType'] ?? ''),
            'checksum_sha256' => (string) ($head['ChecksumSHA256'] ?? ''),
            'checksum_type' => (string) ($head['ChecksumType'] ?? ''),
        ];
    }

    /** Hash the actual stored object when the provider does not expose a full-object SHA-256. */
    public function calculateObjectSha256(MediaAsset $asset): string
    {
        $response = $this->client()->getObject([
            'Bucket' => $this->bucket(), 'Key' => $this->objectKey($asset),
        ]);
        $body = $response['Body'];
        $hash = hash_init('sha256');
        while (! $body->eof()) {
            $chunk = $body->read(1024 * 1024);
            if ($chunk === '') {
                throw new RuntimeException('Stored object checksum read stopped before EOF.');
            }
            hash_update($hash, $chunk);
        }
        return hash_final($hash);
    }

    public function authorizePlayback(MediaAsset $asset, int $ttlSeconds): array
    {
        $renditionRoot = $this->renditionRoot($asset);
        $masterKey = str_ends_with(strtolower($renditionRoot), '.m3u8')
            ? $renditionRoot
            : $renditionRoot.'/master.m3u8';

        $signed = $this->presignGetObject($masterKey, $ttlSeconds);

        return [
            'url' => $signed['url'],
            'manifest_url' => $signed['url'],
            'expires_at' => $signed['expires_at'],
            'expires_in_seconds' => $signed['expires_in_seconds'],
        ];
    }

    /**
     * @return array{url: string, expires_at: string, expires_in_seconds: int}
     */
    public function authorizeRenditionFile(MediaAsset $asset, string $file, int $ttlSeconds): array
    {
        $renditionRoot = $this->renditionRoot($asset);
        $normalized = $this->normalizeRenditionFile($file);
        $key = rtrim($renditionRoot, '/').'/'.$normalized;

        return $this->presignGetObject($key, $ttlSeconds);
    }

    public function deleteVideo(MediaAsset $asset): void
    {
        try {
            $this->client()->deleteObject([
                'Bucket' => $this->bucket(),
                'Key' => $this->objectKey($asset),
            ]);
        } catch (S3Exception $exception) {
            if (! $this->isNotFoundException($exception, 'NoSuchKey')) {
                throw $exception;
            }
        }
    }

    private function isNotFoundException(S3Exception $exception, string $expectedCode): bool
    {
        return $exception->getStatusCode() === 404
            || $exception->getAwsErrorCode() === $expectedCode
            || $exception->getAwsErrorCode() === 'NotFound';
    }

    private function client(): S3Client
    {
        $disk = $this->driverKey === 'r2'
            ? (array) config('filesystems.disks.r2', config('filesystems.disks.s3', []))
            : (array) config('filesystems.disks.s3', []);

        $key = trim((string) ($disk['key'] ?? env($this->driverKey === 'r2' ? 'R2_ACCESS_KEY_ID' : 'AWS_ACCESS_KEY_ID', '')));
        $secret = trim((string) ($disk['secret'] ?? env($this->driverKey === 'r2' ? 'R2_SECRET_ACCESS_KEY' : 'AWS_SECRET_ACCESS_KEY', '')));
        $region = trim((string) ($disk['region'] ?? env($this->driverKey === 'r2' ? 'R2_REGION' : 'AWS_DEFAULT_REGION', 'auto')));
        $endpoint = trim((string) ($disk['endpoint'] ?? env($this->driverKey === 'r2' ? 'R2_ENDPOINT' : 'AWS_ENDPOINT', '')));

        if ($key === '' || $secret === '') {
            throw new RuntimeException(strtoupper($this->driverKey).' credentials are not configured.');
        }

        $config = [
            'version' => 'latest',
            'region' => $region !== '' ? $region : 'us-east-1',
            'credentials' => [
                'key' => $key,
                'secret' => $secret,
            ],
            'use_path_style_endpoint' => (bool) ($disk['use_path_style_endpoint'] ?? ($this->driverKey === 'r2')),
        ];

        if ($endpoint !== '') {
            $config['endpoint'] = $endpoint;
        }

        return new S3Client($config);
    }

    private function bucket(): string
    {
        $disk = $this->driverKey === 'r2'
            ? (array) config('filesystems.disks.r2', config('filesystems.disks.s3', []))
            : (array) config('filesystems.disks.s3', []);

        $bucket = trim((string) ($disk['bucket'] ?? env($this->driverKey === 'r2' ? 'R2_BUCKET' : 'AWS_BUCKET', '')));
        if ($bucket === '') {
            throw new RuntimeException(strtoupper($this->driverKey).' bucket is not configured.');
        }

        return $bucket;
    }

    private function objectKey(MediaAsset $asset): string
    {
        $stored = trim((string) ($asset->source_path ?? ''));
        if ($stored !== '') {
            return ltrim($stored, '/');
        }

        return 'media/'.$asset->id.'/'.ltrim((string) ($asset->original_name ?: 'source.mp4'), '/');
    }

    private function renditionRoot(MediaAsset $asset): string
    {
        $renditionPath = trim((string) ($asset->rendition_path ?? ''));
        if ($renditionPath === '') {
            throw new RuntimeException('Rendition path is required for playback authorization.');
        }

        return trim($renditionPath, '/');
    }

    private function normalizeRenditionFile(string $file): string
    {
        $clean = ltrim(trim($file), '/');
        if ($clean === '' || str_contains($clean, "\0") || str_contains($clean, '\\')) {
            throw new RuntimeException('Invalid rendition file path.');
        }

        $segments = explode('/', $clean);
        if (in_array('', $segments, true) || in_array('.', $segments, true) || in_array('..', $segments, true)) {
            throw new RuntimeException('Invalid rendition file path.');
        }

        return $clean;
    }

    /**
     * @return array{url: string, expires_at: string, expires_in_seconds: int}
     */
    private function presignGetObject(string $key, int $ttlSeconds): array
    {
        $ttl = max(30, min($ttlSeconds, 3600));
        $client = $this->client();
        $command = $client->getCommand('GetObject', [
            'Bucket' => $this->bucket(),
            'Key' => $key,
        ]);
        $presigned = $client->createPresignedRequest($command, "+{$ttl} seconds");

        return [
            'url' => (string) $presigned->getUri(),
            'expires_at' => gmdate(DATE_ATOM, time() + $ttl),
            'expires_in_seconds' => $ttl,
        ];
    }
}
