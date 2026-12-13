# Laravel queue architecture

Laravel is the queue producer and worker runtime. Queue drivers are configured
in `apps/api/config/queue.php`; local development defaults to the database
driver and deployments can use Redis. Media jobs use the separate
`MEDIA_QUEUE_CONNECTION`, keeping their six-hour visibility timeout from
delaying ordinary jobs. Dedicated Compose services run ordinary jobs, media
processing jobs, and the Laravel scheduler from the same API image.
RabbitMQ and the separate Go worker are no longer part of the active runtime.

## Media job lifecycle

`MediaQueueDispatcher` maps existing media dispatch call sites to Laravel jobs.
`ProcessMediaTranscode` claims the persisted `media_processing_jobs` row with a
token, stages private or S3-compatible input, invokes FFmpeg/ffprobe, writes
HLS and DASH output plus a poster, updates progress, and marks the media asset
ready only after all outputs are stored. The asset then waits for manual QC as
before. The database row remains the admin UI's source of truth for progress,
failure, cancellation, and retry. Laravel queue payloads are dispatched after
the surrounding database transaction commits.

The media worker has a six-hour timeout; `QUEUE_RETRY_AFTER` on the media
connection must exceed that timeout. A retry is safe only after the previous media job is idle or failed;
the processing token prevents a stale job from completing over a newer
attempt. The ordinary queue worker uses a short timeout so long transcodes do
not block notifications and other application jobs.

## Local operations

`docker compose up -d` starts `queue`, `media-queue`, and `scheduler` alongside
the API. The API image includes FFmpeg and ffprobe. `queue:work` consumes
`default,notifications`; `media-queue` consumes `media-high,media,media-low`.
The scheduler runs `schedule:work`; scheduled application maintenance stays in
Laravel's console Kernel. Queue health and aggregate queued/reserved/failed
counts are reported by the admin operations API.

## Compatibility limits

The Laravel implementation packages H.264/AAC HLS and DASH renditions,
source/external audio, subtitle tracks, and a poster. Optional AES-128 HLS
encryption is supported when both key settings are configured. Commercial DRM
packaging is not implemented in this queue job; DRM-required assets fail
closed with `drm_packager_unavailable`. Validate that requirement before
migrating any production assets that depend on the former external DRM packager. Existing
RabbitMQ volumes are left intact by this source change; no volume deletion or
database migration is performed.
