# Bunny Stream integration

## Implemented source path

The admin Media Manager calls the existing Laravel upload authorization
endpoint. Laravel checks the uploader, file constraints, category, replacement
relationship, and any existing resumable session; it creates the local asset,
creates one Bunny video record, and returns only the TUS endpoint, expiring
authorization headers, and metadata needed by `tus-js-client`. The API key is
never sent to the browser. TUS transfers video bytes directly from the browser
to Bunny. Resume requests are scoped to the authenticated owner and the
server-stored provider video ID. Completion also fetches the provider video
through the authenticated server API before recording completion.

Bunny Stream performs encoding. The requested output profile is sent in the
documented `EnabledResolutions` TUS header; the provider may omit outputs based
on source dimensions or library support. The Media Manager displays only
resolutions reported by the provider. Encoding completion does not mean QC or
publication approval.

The webhook is `POST /api/webhooks/bunny-stream`. Laravel validates the
configured signature headers and raw request body, library ID, event shape,
and event ID. It stores an idempotency record, locates the exact provider video
and asset, fetches current provider status, and then synchronizes status and
metadata. Missing/out-of-order deliveries are additionally covered by a
bounded Laravel scheduled reconciliation command and the authorized
**Refresh provider status** action.

Customer playback retains Laravel publication, entitlement, geographic,
profile, device, and concurrency authorization before issuing a short-lived,
video-directory-scoped CDN token. The playback heartbeat renews that token.
Previously issued URLs may remain usable until their expiry; stopping the
application session does not revoke an already issued Bunny token.

## Important limitations

- CDN path-token authorization does not provide per-session rendition
  restrictions. The existing entitlement check rejects Bunny playback when a
  plan has a maximum video quality. This is a deliberate fail-closed behavior;
  solve it with a verified delivery design before using Bunny for those plans.
- Bunny track upload/removal is not wired to provider resources. The API
  returns an explicit unsupported response for Bunny tracks to avoid a local
  record diverging from playback.
- Bunny-side processing cannot be cancelled or retried through the current
  adapter. The application will not enqueue a Go/FFmpeg transcode for a Bunny
  asset. Refresh status and use the provider's supported operations through
  the authorized provider workflow.
- Storage dashboard values are local source-size estimates; Bunny storage and
  bandwidth statistics are not integrated. Connection status is unverified
  until the separate live verification procedure is performed.
- Original retention flags are application configuration only; they do not
  change Bunny library retention. DRM is not implemented or provisioned.
- The admin preview uses the authorized HLS URL and the existing HTML video
  element. Native HLS support varies by browser; adaptive quality controls and
  alternate audio/subtitle selection are not implemented for this preview.
- A local media record may remain failed if remote video creation fails after
  local initialization. Reconcile this partial failure before manual cleanup.
  Do not delete remote assets that are active, retained by another version, or
  referenced by published content.
- Expired TUS sessions are marked expired by the existing hourly cleanup and
  are not remotely deleted automatically, because the app cannot prove whether
  a TUS upload completed just before its callback was lost. An authorized
  cancellation/retry can request safe provider cleanup after dependency checks;
  otherwise reconcile the retained remote video manually.

## Verification deferred

No Bunny account, library, TUS transfer, encoding job, webhook, CDN playback,
or customer session was exercised for this implementation. Before enabling in
an environment, separately review/apply the additive migration and verify:

1. Library API credentials, CDN hostname, token key, webhook signature
   headers, exact TUS CORS origins, and app secrets using a non-production
   Bunny library.
2. Admin permission enforcement, multi-file direct upload, pause/resume,
   interrupted recovery, authorization renewal, duplicate handling, cancel,
   upload expiry, and remote/local partial failures.
3. Webhook authentication, duplicates, invalid signatures, missing assets,
   delayed/out-of-order notifications, provider API outages, and reconciliation
   behavior.
4. Actual returned resolutions, duration, dimensions, storage metadata,
   thumbnail, manifest/segment availability, and behavior for failed or partial
   encodes.
5. QC review, replacement activation/rollback, archive/restore, deletion
   dependencies, and preservation of published playback.
6. Browser HLS behavior, signed token expiry/renewal, all nested media resource
   requests, guest/free playback, subscription entitlement, and the fail-closed
   quality-cap behavior.
7. Migration compatibility and the required API/admin/worker checks under the
   repository's normal verification workflow.

Do not interpret source-level completion, static configuration presence, or
successful migration parsing as proof of provider connectivity or operational
readiness.
