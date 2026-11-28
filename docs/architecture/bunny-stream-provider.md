# Bunny Stream provider architecture

The existing application remains the source of truth for media ownership,
versions, review, publication, customer entitlements, playback sessions, and
authorization. Bunny is an optional provider selected for a new upload; each
asset keeps its provider identifiers so changing the default does not migrate
or change existing media. `MEDIA_PROVIDER=local` remains the default.

For Bunny-managed uploads, the browser receives short-lived TUS authorization
from Laravel and sends video bytes directly to Bunny. Laravel never returns
the library API key. Bunny handles source storage and standard transcoding;
Laravel receives a webhook hint, confirms state through the authenticated
provider API, and updates the existing asset and processing job. The existing
Go/FFmpeg queue remains the local provider path and is not invoked for Bunny
assets.

## Security and readiness

- API, CDN token, and webhook credentials are server-side configuration only.
- Playback uses a path-scoped Bunny CDN token for one video directory and a
  short expiry. Playback renewal signs a fresh URL after the existing session
  heartbeat checks. Already issued URLs can remain usable until expiry.
- Webhook events are deduplicated and treated as hints. The application fetches
  current provider state before changing readiness. Webhooks do not approve
  QC, activate versions, or publish content.
- Bunny readiness requires provider status `finished`, at least one reported
  rendition, and a positive duration. The asset still enters manual quality
  review; the application does not claim it has independently decoded every
  stream or checked manifest delivery.
- The current path-token authorization cannot enforce a plan-specific maximum
  rendition. Customer playback therefore fails closed when the entitlement
  service returns a quality cap. Do not enable Bunny for capped subscriptions
  until a delivery configuration securely enforces the cap.
- The current implementation does not perform DRM. The setting is disabled by
  default; a requested flag is informational and does not provision a license
  service.

## Provider capabilities and known boundaries

The Bunny adapter currently supports video creation, resumable upload
authorization, provider state/metadata retrieval, protected preview and
playback URL signing, and remote video deletion for cancellation of an
uncompleted upload. Local archive is metadata-only and never removes a remote
video. Replacement uploads use a separate Bunny video and leave the previous
version intact.

The adapter does not currently support Bunny-side audio/subtitle mutations,
per-job provider transcode retry/cancel, provider storage analytics, provider
health probes, DRM licenses, or remote asset purge/retention workflows. These
operations must return an explicit unsupported response; they must not create
local-only tracks, fake queue jobs, or imply a provider operation succeeded.
Network tier, original retention, and library-level encoding policies are
managed in the Bunny dashboard. The settings screen identifies these as
dashboard-managed or unverified. Application storage totals remain metadata
estimates, not provider-reported usage or an invoice estimate.

## Data changes

Migration `2026_11_28_000001_add_media_provider_fields` adds provider IDs and
state, direct-upload session linkage, nullable source checksum, and webhook
event deduplication records. It is additive and has a forward-only rollback
because these identifiers and event records are operational history. Review
it against the deployed schema before applying.

Detailed setup and the deferred runtime verification checklist are in
[`docs/integrations/bunny-stream.md`](../integrations/bunny-stream.md) and
[`docs/development/bunny-stream-configuration.md`](../development/bunny-stream-configuration.md).
