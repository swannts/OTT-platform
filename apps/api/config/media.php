<?php

return [
    'ffmpeg_binary' => env('FFMPEG_BINARY', 'ffmpeg'),
    'ffprobe_binary' => env('FFPROBE_BINARY', 'ffprobe'),
    'h264_preset' => env('MEDIA_H264_PRESET', 'veryfast'),
    'transcode_heights' => array_values(array_filter(array_map('intval', explode(',', (string) env('MEDIA_TRANSCODE_HEIGHTS', '360,720,1080'))))),
    'transcode_bitrates' => [240 => 400, 360 => 800, 480 => 1400, 720 => 2800, 1080 => 5000, 1440 => 10000, 2160 => 20000],
    'hls_encryption_key_hex' => env('HLS_ENCRYPTION_KEY_HEX', ''),
    'hls_encryption_key_url' => env('HLS_ENCRYPTION_KEY_URL', ''),
    'cdn_provider' => env('MEDIA_CDN_PROVIDER', env('CDN_PROVIDER', '')),
    'cloudflare_account_id' => env('CLOUDFLARE_ACCOUNT_ID', ''),
    'cloudflare_revocation_namespace_id' => env('CLOUDFLARE_REVOKED_SESSIONS_KV_ID', ''),
    'cloudflare_api_token' => env('CLOUDFLARE_API_TOKEN', ''),
    // Provider credentials and URLs are deployment secrets; the admin API exposes presence only.
    'drm_provider' => env('MEDIA_DRM_PROVIDER', 'none'),
    'drm_policy' => env('MEDIA_DRM_POLICY', 'paid_only'), // explicit | paid_only | always
    'drm_license_url' => env('MEDIA_DRM_LICENSE_URL'),
    'drm_certificate_url' => env('MEDIA_DRM_CERTIFICATE_URL'),
    'drm_secret' => env('MEDIA_DRM_SECRET'),
    'drm_allowed_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('MEDIA_DRM_ALLOWED_HOSTS', ''))))),
];
