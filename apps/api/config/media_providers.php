<?php

return [
    'default' => env('MEDIA_PROVIDER', 'local'),
    'bunny' => [
        'enabled' => (bool) env('BUNNY_STREAM_ENABLED', false),
        'library_id' => env('BUNNY_STREAM_LIBRARY_ID', env('BUNNY_VIDEO_KEY')),
        'api_key' => env('BUNNY_STREAM_API_KEY'),
        'read_only_api_key' => env('BUNNY_STREAM_READ_ONLY_API_KEY'),
        'cdn_hostname' => env('BUNNY_STREAM_CDN_HOSTNAME', env('BUNNY_CDN_HOSTNAME')),
        'token_auth_key' => env('BUNNY_STREAM_TOKEN_AUTH_KEY'),
        'webhook_secret' => env('BUNNY_STREAM_WEBHOOK_SECRET'),
        'upload_expiry_seconds' => (int) env('BUNNY_STREAM_UPLOAD_EXPIRY_SECONDS', 86400),
        'playback_token_ttl' => (int) env('BUNNY_STREAM_PLAYBACK_TOKEN_TTL', 300),
        'preview_token_ttl' => (int) env('BUNNY_STREAM_PREVIEW_TOKEN_TTL', 300),
        'keep_original' => (bool) env('BUNNY_STREAM_KEEP_ORIGINAL', false),
        'drm_enabled' => (bool) env('BUNNY_STREAM_DRM_ENABLED', false),
        'resolutions' => env('BUNNY_STREAM_RESOLUTIONS', '240p,360p,480p,720p,1080p'),
        'api_base_url' => 'https://video.bunnycdn.com/library',
        'tus_endpoint' => 'https://video.bunnycdn.com/tusupload',
    ],
];
