# Milestone 15 extension: Bunny Stream

**Source implementation: partial; runtime verification not performed.** This
extension adds Bunny as an optional provider while preserving the existing
Laravel business rules and local Go/FFmpeg path. Bunny is disabled by default.

## Completed in source

- Added configuration placeholders and server-side provider credentials; no
  secrets were added. Legacy Bunny library/hostname variables remain supported
  as fallbacks.
- Added an additive migration for provider identity/status, provider-linked
  upload sessions, nullable source checksum for remote uploads, and webhook
  event deduplication. The migration was not executed.
- Added a TUS direct-upload path to Laravel's existing media upload API and
  `tus-js-client` resumable upload support to the existing admin queue. The
  browser receives only short-lived upload authorization, never the API key.
- Added provider metadata synchronization, bounded scheduled reconciliation,
  and an authenticated/deduplicated webhook that confirms event state through
  the provider API.
- Added provider filtering/details/status UI and a manual provider refresh
  action. The provider screen reports configuration presence without probing
  Bunny.
- Added short-lived, video-directory-scoped preview/playback URLs and playback
  token renewal through the existing session heartbeat. Existing customer
  authorization remains in Laravel.
- Bunny-generated provider status is not treated as QC approval or publication.
  Replacements use separate provider video records. Archive remains local
  metadata-only.
- Bunny track mutation, provider-side transcode retry/cancel, storage analytics,
  DRM, and provider health probes fail closed or are marked unavailable rather
  than simulating success.
- Added architecture, configuration, integration, and deferred verification
  documentation. See [provider architecture](../architecture/bunny-stream-provider.md),
  [integration guide](../integrations/bunny-stream.md), and
  [configuration guide](../development/bunny-stream-configuration.md).

## Required configuration and provider work

Set `MEDIA_PROVIDER=bunny` and `BUNNY_STREAM_ENABLED=true` only after secrets
are injected into the API environment and the Bunny dashboard is configured.
Required values are `BUNNY_STREAM_LIBRARY_ID`, `BUNNY_STREAM_API_KEY`,
`BUNNY_STREAM_CDN_HOSTNAME`, `BUNNY_STREAM_TOKEN_AUTH_KEY`, and the documented
webhook signing configuration. Configure TUS CORS for exact admin origins,
the webhook URL/signature, standard encoding/resolutions, and CDN token auth
through Bunny's dashboard. No account/library or paid setting was changed.

## Known functional limits

- CDN path token authorization cannot enforce per-customer rendition ceilings.
  Playback therefore returns unavailable when existing entitlements require a
  maximum quality. Resolve this securely before enabling Bunny for those plans.
- Admin preview depends on browser HLS support; alternate audio/subtitle
  selection and quality selection are not implemented in that preview.
- Track upload/removal and provider-side transcode retry/cancel are not
  supported. These paths do not write local-only tracks or queue local
  transcodes for Bunny assets.
- Storage usage remains an estimate from local asset metadata. Bunny bandwidth,
  encoded-storage totals, health/connectivity, network tier, and billing are not
  reported. Retention and DRM flags do not modify Bunny account settings.
- Provider completion metadata does not independently validate every
  manifest/segment in a live CDN request. Runtime delivery and source/licensing
  policy require separate verification.

## Files and validation status

Implementation touches `apps/api` provider configuration, migration, upload,
playback, webhook and reconciliation paths, and `apps/admin` media upload,
provider status and asset details. `apps/admin` adds `tus-js-client` to the
package manifests/lockfiles. No Flutter files or Go worker behavior changed.

No tests, lint, static analysis, build, migration, Docker rebuild, provider API
call, upload, encoding, or playback test was run, per the implementation
constraints. The verification checklist is in the integration guide and must
be completed separately before relying on this integration operationally.
