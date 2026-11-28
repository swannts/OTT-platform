# Bunny Stream configuration

Bunny is disabled unless explicitly enabled. For local Compose development,
configure these values in the repository-root `.env` file. `compose.yaml`
passes them only to the Laravel API container; they are not added to the web or
admin browser bundles. For deployed environments, use the deployment secret
store instead. Never commit populated secret values:

```dotenv
MEDIA_PROVIDER=local
BUNNY_STREAM_ENABLED=false
BUNNY_STREAM_LIBRARY_ID=
BUNNY_STREAM_API_KEY=
BUNNY_STREAM_READ_ONLY_API_KEY=
BUNNY_STREAM_CDN_HOSTNAME=
BUNNY_STREAM_TOKEN_AUTH_KEY=
BUNNY_STREAM_WEBHOOK_SECRET=
BUNNY_STREAM_UPLOAD_EXPIRY_SECONDS=86400
BUNNY_STREAM_PLAYBACK_TOKEN_TTL=300
BUNNY_STREAM_PREVIEW_TOKEN_TTL=300
BUNNY_STREAM_KEEP_ORIGINAL=false
BUNNY_STREAM_DRM_ENABLED=false
BUNNY_STREAM_RESOLUTIONS=240p,360p,480p,720p,1080p
```

`BUNNY_STREAM_API_KEY` is used only by Laravel for the Stream library API and
TUS authorization signature generation. `BUNNY_STREAM_TOKEN_AUTH_KEY` is the
CDN token-authentication key. `BUNNY_STREAM_WEBHOOK_SECRET` is the configured
webhook HMAC key; when omitted, the configured read-only library key is used
for webhook verification. Keep these secrets separate where the Bunny
dashboard supports it. The admin API exposes whether a secret is present,
never its value.

The existing `BUNNY_VIDEO_KEY` and `BUNNY_CDN_HOSTNAME` variables are accepted
as fallbacks for Stream library ID and CDN hostname during migration. New
deployments should use the names above. Other legacy Bunny Storage variables
are for a separate storage integration and are not used by this Stream path.

After changing local values, recreate/restart the API container so Compose
passes the updated environment into Laravel, then refresh Laravel's cached
configuration if configuration caching is enabled. The Media Manager's **Providers**
section reports configuration presence, token lifetimes, requested upload
resolutions, last local synchronization, and last received webhook. It does
not connect to Bunny during page load. A positive configuration indicator is
not a successful connectivity check.

## Bunny dashboard tasks

Before enabling uploads, create/configure the Stream library through the
authorized Bunny account workflow, set standard encoding and supported
resolutions, configure the Stream webhook URL to
`POST /api/webhooks/bunny-stream`, and enable the documented signature headers
with the same signing secret configured above. Configure TUS CORS for the
exact admin origin(s). Set the CDN hostname and token-authentication key for
the Stream pull zone. The implementation does not change dashboard settings,
network tier, storage replication, original-file retention, or commercial DRM.

Keep `MEDIA_PROVIDER=local` until the separate provider verification checklist
has passed. Selecting `bunny` routes newly started video uploads to TUS; it
does not migrate older local assets. Unsupported provider capabilities and
subscription quality restrictions are described in the integration guide.
