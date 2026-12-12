<?php

namespace App\Services\Integrations;

use App\Models\Setting;
use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

final class IntegrationSettingsService
{
    private const SECRET_KEYS = [
        'google_client_secret', 'facebook_client_secret', 'bunny_api_key',
        'bunny_read_only_api_key', 'bunny_token_auth_key', 'bunny_webhook_secret',
    ];

    public function __construct(private readonly AdminAuditLogger $audit) {}

    public function overview(): array
    {
        return [
            'google' => [
                'enabled' => $this->boolean('google_enabled', (bool) Setting::get('is_google_login', false)),
                'client_id' => $this->value('google_client_id', (string) (Setting::get('google_publickey') ?: config('services.google.client_id', ''))),
                'redirect_uri' => $this->value('google_redirect_uri', (string) config('services.google.redirect', '')),
                'client_secret_configured' => $this->secret('google_client_secret', (string) (Setting::get('google_secretkey') ?: config('services.google.client_secret', ''))) !== '',
            ],
            'facebook' => [
                'enabled' => $this->boolean('facebook_enabled', false),
                'client_id' => $this->value('facebook_client_id', (string) config('services.facebook.client_id', '')),
                'redirect_uri' => $this->value('facebook_redirect_uri', (string) config('services.facebook.redirect', '')),
                'client_secret_configured' => $this->secret('facebook_client_secret', (string) config('services.facebook.client_secret', '')) !== '',
            ],
            'bunny' => [
                'enabled' => $this->boolean('bunny_enabled', (bool) config('media_providers.bunny.enabled', false)),
                'default_provider' => $this->defaultProvider(),
                'library_id' => $this->value('bunny_library_id', (string) config('media_providers.bunny.library_id', '')),
                'cdn_hostname' => $this->value('bunny_cdn_hostname', (string) config('media_providers.bunny.cdn_hostname', '')),
                'api_key_configured' => $this->secret('bunny_api_key', (string) config('media_providers.bunny.api_key', '')) !== '',
                'read_only_api_key_configured' => $this->secret('bunny_read_only_api_key', (string) config('media_providers.bunny.read_only_api_key', '')) !== '',
                'token_auth_key_configured' => $this->secret('bunny_token_auth_key', (string) config('media_providers.bunny.token_auth_key', '')) !== '',
                'webhook_secret_configured' => $this->secret('bunny_webhook_secret', (string) config('media_providers.bunny.webhook_secret', '')) !== '',
                'upload_expiry_seconds' => (int) $this->value('bunny_upload_expiry_seconds', (string) config('media_providers.bunny.upload_expiry_seconds', 86400)),
                'playback_token_ttl' => (int) $this->value('bunny_playback_token_ttl', (string) config('media_providers.bunny.playback_token_ttl', 300)),
                'preview_token_ttl' => (int) $this->value('bunny_preview_token_ttl', (string) config('media_providers.bunny.preview_token_ttl', 300)),
                'resolutions' => $this->value('bunny_resolutions', (string) config('media_providers.bunny.resolutions', '240p,360p,480p,720p,1080p')),
                'keep_original' => $this->boolean('bunny_keep_original', (bool) config('media_providers.bunny.keep_original', false)),
            ],
        ];
    }

    public function save(User $actor, array $data): array
    {
        $settings = [];
        foreach (['google', 'facebook'] as $provider) {
            foreach (['enabled', 'client_id', 'client_secret', 'redirect_uri'] as $field) {
                $inputKey = "{$provider}_{$field}";
                if (array_key_exists($inputKey, $data) && ! ($field === 'client_secret' && trim((string) $data[$inputKey]) === '')) {
                    $settings[$inputKey] = $field === 'client_secret' ? Crypt::encryptString(trim((string) $data[$inputKey])) : $data[$inputKey];
                }
            }
        }

        foreach (['enabled', 'default_provider', 'library_id', 'api_key', 'read_only_api_key', 'cdn_hostname', 'token_auth_key', 'webhook_secret', 'upload_expiry_seconds', 'playback_token_ttl', 'preview_token_ttl', 'resolutions', 'keep_original'] as $field) {
            $inputKey = "bunny_{$field}";
            if (array_key_exists($inputKey, $data) && ! (in_array($field, ['api_key', 'read_only_api_key', 'token_auth_key', 'webhook_secret'], true) && trim((string) $data[$inputKey]) === '')) {
                $settings[$inputKey] = in_array($field, ['api_key', 'read_only_api_key', 'token_auth_key', 'webhook_secret'], true)
                    ? Crypt::encryptString(trim((string) $data[$inputKey]))
                    : (is_bool($data[$inputKey]) ? ($data[$inputKey] ? '1' : '0') : (string) $data[$inputKey]);
            }
        }

        foreach (['google', 'facebook'] as $provider) {
            if (! (bool) ($data["{$provider}_enabled"] ?? $this->boolean("{$provider}_enabled", false))) continue;
            $clientId = trim((string) ($data["{$provider}_client_id"] ?? $this->value("{$provider}_client_id")));
            $legacySecret = $provider === 'google'
                ? (string) (Setting::get('google_secretkey') ?: config('services.google.client_secret', ''))
                : (string) config('services.facebook.client_secret', '');
            $clientSecret = filled($data["{$provider}_client_secret"] ?? null)
                ? trim((string) $data["{$provider}_client_secret"])
                : $this->secret("{$provider}_client_secret", $legacySecret);
            $redirect = trim((string) ($data["{$provider}_redirect_uri"] ?? $this->value("{$provider}_redirect_uri")));
            if ($clientId === '' || $clientSecret === '' || $redirect === '') {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    "{$provider}_enabled" => ucfirst($provider).' requires a client ID, client secret, and redirect URI before it can be enabled.',
                ]);
            }
        }

        $bunnyEnabled = (bool) ($data['bunny_enabled'] ?? $this->boolean('bunny_enabled', false));
        if ($bunnyEnabled) {
            $libraryId = trim((string) ($data['bunny_library_id'] ?? $this->value('bunny_library_id')));
            $apiKey = filled($data['bunny_api_key'] ?? null) ? trim((string) $data['bunny_api_key']) : $this->secret('bunny_api_key', (string) config('media_providers.bunny.api_key', ''));
            $cdnHost = trim((string) ($data['bunny_cdn_hostname'] ?? $this->value('bunny_cdn_hostname')));
            $tokenKey = filled($data['bunny_token_auth_key'] ?? null) ? trim((string) $data['bunny_token_auth_key']) : $this->secret('bunny_token_auth_key', (string) config('media_providers.bunny.token_auth_key', ''));
            $readOnlyKey = filled($data['bunny_read_only_api_key'] ?? null) ? trim((string) $data['bunny_read_only_api_key']) : $this->secret('bunny_read_only_api_key', (string) config('media_providers.bunny.read_only_api_key', ''));
            $webhookSecret = filled($data['bunny_webhook_secret'] ?? null) ? trim((string) $data['bunny_webhook_secret']) : $this->secret('bunny_webhook_secret', (string) config('media_providers.bunny.webhook_secret', ''));
            if ($libraryId === '' || $apiKey === '' || $cdnHost === '' || $tokenKey === '' || ($readOnlyKey === '' && $webhookSecret === '')) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'bunny_enabled' => 'Bunny Stream requires a library ID, API key, CDN hostname, token authentication key, and webhook verification credential before it can be enabled.',
                ]);
            }
        }

        $defaultProvider = (string) ($data['bunny_default_provider'] ?? $this->defaultProvider());
        if ($defaultProvider === 'bunny' && ! $bunnyEnabled) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'bunny_default_provider' => 'Enable and configure Bunny Stream before selecting it as the default media provider.',
            ]);
        }

        DB::transaction(function () use ($settings, $actor): void {
            foreach ($settings as $key => $value) {
                Setting::updateOrCreate(
                    ['name' => 'integration_'.$key],
                    ['val' => $value, 'type' => 'string', 'datatype' => 'misc', 'updated_by' => $actor->getKey()]
                );
            }
        });

        foreach ($settings as $key => $_value) {
            Cache::forget('runtime_integration.'.str_replace('_', '.', $key));
        }

        $this->audit->record($actor, 'settings.integrations.updated', Setting::class, 'integrations', null, [
            'keys' => array_keys($settings),
        ]);

        return $this->overview();
    }

    public function value(string $key, string $fallback = ''): string
    {
        return (string) $this->stored($key, $fallback);
    }

    public function boolean(string $key, bool $fallback = false): bool
    {
        return filter_var($this->stored($key, $fallback ? '1' : '0'), FILTER_VALIDATE_BOOLEAN);
    }

    public function secret(string $key, string $fallback = ''): string
    {
        $raw = $this->storedRaw($key);
        if ($raw === null || $raw === '') return $fallback;
        try {
            return Crypt::decryptString($raw);
        } catch (DecryptException) {
            Log::critical('Integration secret could not be decrypted.', ['integration_setting' => $key]);
            throw new RuntimeException("Integration secret [{$key}] cannot be decrypted.");
        }
    }

    public function applySocialProvider(string $provider): bool
    {
        if (! in_array($provider, ['google', 'facebook'], true)) return false;
        $settings = $this->overview()[$provider];
        if (! $settings['enabled'] || $settings['client_id'] === '' || ! $settings['client_secret_configured'] || $settings['redirect_uri'] === '') return false;

        config(["services.{$provider}.client_id" => $settings['client_id']]);
        config(["services.{$provider}.client_secret" => $this->secret("{$provider}_client_secret", (string) config("services.{$provider}.client_secret", ''))]);
        config(["services.{$provider}.redirect" => $settings['redirect_uri']]);

        return true;
    }

    public function bunny(string $key): mixed
    {
        $fallback = config("media_providers.bunny.{$key}");
        $settingKey = match ($key) {
            'enabled' => 'bunny_enabled',
            'library_id' => 'bunny_library_id',
            'api_key' => 'bunny_api_key',
            'read_only_api_key' => 'bunny_read_only_api_key',
            'cdn_hostname' => 'bunny_cdn_hostname',
            'token_auth_key' => 'bunny_token_auth_key',
            'webhook_secret' => 'bunny_webhook_secret',
            'upload_expiry_seconds' => 'bunny_upload_expiry_seconds',
            'playback_token_ttl' => 'bunny_playback_token_ttl',
            'preview_token_ttl' => 'bunny_preview_token_ttl',
            'resolutions' => 'bunny_resolutions',
            'keep_original' => 'bunny_keep_original',
            default => null,
        };
        if ($settingKey === null) return $fallback;
        if (in_array($key, ['api_key', 'read_only_api_key', 'token_auth_key', 'webhook_secret'], true)) return $this->secret($settingKey, (string) $fallback);
        if ($key === 'enabled' || $key === 'keep_original') return $this->boolean($settingKey, (bool) $fallback);
        return $this->value($settingKey, (string) $fallback);
    }

    public function defaultProvider(): string
    {
        $provider = $this->value('bunny_default_provider', (string) config('media_providers.default', 'local'));
        return in_array($provider, ['local', 'bunny'], true) ? $provider : 'local';
    }

    private function stored(string $key, mixed $fallback): mixed
    {
        $stored = $this->storedRaw($key);
        if ($stored === null) return $fallback;
        if (in_array($key, self::SECRET_KEYS, true)) return $stored;
        return $stored;
    }

    private function storedRaw(string $key): ?string
    {
        return Cache::remember('runtime_integration.'.str_replace('_', '.', $key), 60, static function () use ($key): ?string {
            $value = Setting::query()->where('name', 'integration_'.$key)->value('val');
            return $value === null ? null : (string) $value;
        });
    }
}
