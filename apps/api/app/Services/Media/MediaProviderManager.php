<?php

namespace App\Services\Media;

use App\Services\Media\Contracts\MediaProvider;
use RuntimeException;

final class MediaProviderManager
{
    /** @var array<string, MediaProvider> */
    private array $providers = [];

    /** @param array<string, MediaProvider> $providers */
    public function __construct(array $providers = [])
    {
        foreach ($providers as $key => $provider) {
            $this->register((string) $key, $provider);
        }
    }

    public function register(string $key, MediaProvider $provider): self
    {
        $this->providers[$key] = $provider;

        return $this;
    }

    public function defaultKey(): string
    {
        return app(\App\Services\Integrations\IntegrationSettingsService::class)->defaultProvider();
    }

    public function for(string $key): MediaProvider
    {
        if (isset($this->providers[$key])) {
            return $this->providers[$key];
        }

        throw new RuntimeException("Media provider [{$key}] does not expose the requested managed-video capability.");
    }
}
