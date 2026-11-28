<?php

namespace App\Services\Media;

use App\Services\Media\Contracts\MediaProvider;
use RuntimeException;

final class MediaProviderManager
{
    public function __construct(private readonly BunnyStreamProvider $bunny) {}

    public function defaultKey(): string
    {
        return (string) config('media_providers.default', 'local');
    }

    public function for(string $key): MediaProvider
    {
        if ($key === 'bunny') return $this->bunny;
        throw new RuntimeException("Media provider [{$key}] does not expose the requested managed-video capability.");
    }
}
