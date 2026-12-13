# Media processing architecture

Laravel persists each request in `media_processing_jobs` and dispatches a
`ProcessMediaTranscode` Laravel queue job. The database row remains the source
of truth for admin progress, retry, cancellation, and failure reporting.

## Job lifecycle

Jobs record `queued`, `processing`, `completed`, `failed`, or `cancelled`
status, attempts, maximum attempts, an ownership token, worker name, stage,
progress, timestamps, and sanitized failure information. A queue job claims
the row under a transaction and records a unique processing token. Heartbeats
and completion updates require that same token, preventing an old attempt from
overwriting a newer one. Cancellation changes job state in the API. Outputs
remain job-specific until processing completes.

The Laravel job probes source media, builds source-aware HLS variants and DASH,
includes external audio/subtitle tracks, and generates a poster. It does not
upscale above the source height. Default rendition heights are 360p, 720p, and
1080p; progress is a stage estimate rather than FFmpeg frame-level completion.
Generated files are stored on the asset's private or supported S3-compatible
disk. An asset is marked ready after its outputs are stored, then awaits manual
quality review.

## Configuration and operations

- `MEDIA_TRANSCODE_HEIGHTS`: comma-separated target heights; default
  `360,720,1080`.
- `MEDIA_H264_PRESET`: FFmpeg H.264 preset; default `veryfast`.
- `FFMPEG_BINARY` and `FFPROBE_BINARY`: executable paths; default to `ffmpeg`
  and `ffprobe`.
- `MEDIA_QUEUE_CONNECTION`: defaults to `database` locally and `redis` in the
  production Compose file.
- `HLS_ENCRYPTION_KEY_HEX` and `HLS_ENCRYPTION_KEY_URL`: optional AES-128 HLS
  segment encryption; configure both together and keep the key in deployment
  secrets.
- `QUEUE_RETRY_AFTER`: media queue visibility timeout; it must exceed the
  media worker's 21,600-second timeout; default `21660`.

Compose runs separate ordinary and media queue workers so long transcodes do
not hold up regular jobs. The scheduler runs Laravel's `schedule:work`. The API
image includes FFmpeg and ffprobe. Admin operations health aggregates queue
backlog and failed jobs.

Commercial DRM packaging is currently unsupported by the Laravel transcode
job. DRM-required assets fail closed with `drm_packager_unavailable`; they are
not published without encryption. Optional AES-128 HLS encryption does not
replace commercial DRM. No local or production database migration is performed
as part of this queue-runtime change.
