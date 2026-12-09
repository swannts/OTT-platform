# OTT administration capabilities

The admin portal is a Next.js client of the Laravel admin API. Authorization is enforced by Laravel permissions as well as the admin navigation.

## Added in this change

- **Live TV operations:** `/dashboard/live-tv` lists channel configuration, edits the EPG, blocks overlapping schedules per channel, records live/completed/cancelled transitions, and offers reason-required emergency channel takedown and restore actions. Mutations are audited. Times are entered and stored as UTC.
- **Content rights:** Content licensing now supports acquisition records, ISO territory sets, contract references and notes, private PDF/DOC/DOCX attachments, and an expiry watch for contracts ending within 90 days. Active contracts for the same catalog item cannot overlap in both date and territory. Contract downloads require content-view permission and are audited.
- **Homepage controls:** The editor previews the current row order and premium card, stores the previous published config on save, lists saved versions, and restores a selected version while saving the current config for subsequent rollback. Saves and restores are audited.

## Existing admin surfaces

The broader platform already provides catalog video drafts and content review; playback date/territory licensing; customer support lookup, account/subscription/payment summaries, device and playback-session actions; regional subscription pricing, coupons and performance reports; campaign approvals and homepage banners/layout; private media ingestion, processing, quality review, audio/subtitle tracks and provider status; audit-log export; and approval controls for campaigns, content publication, and refunds.

Media-library filters can be saved privately by any media viewer. Staff with `media.saved_searches.share` can share their own saved filters with other staff authorized to view media, then revoke that sharing. Shared searches contain only validated asset-list filters; their owner remains the only person who can change sharing or delete them.

The added Live TV page reports whether stream configuration exists. It does not probe arbitrary channel URLs or claim provider playback health. Live-TV transport health needs an allowlisted provider/monitor integration. The catalog admin still needs richer season/episode, cast/crew, genre, and bulk-import workflows; rights contracts currently have create/upload/read flows, with no replace/deactivate UI; homepage layout publishes on save and has a summary preview rather than a full customer-site rendering sandbox. Those items remain follow-up work.

## Schema and access

Apply the additive migrations `2026_12_01_000002` through `2026_12_01_000004` to enable EPG schedules, homepage revisions, and rights contracts. The new `operations.livetv.*` permissions are registered in `RbacRegistry`; synchronize the canonical permission catalog through the existing RBAC seeder/workflow before granting them to staff. Existing protected data is not removed by these migrations' rollback paths.
