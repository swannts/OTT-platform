<?php

return [
    // Provider credentials and URLs are deployment secrets; the admin API exposes presence only.
    'drm_provider' => env('MEDIA_DRM_PROVIDER', 'none'),
    'drm_license_url' => env('MEDIA_DRM_LICENSE_URL'),
    'drm_certificate_url' => env('MEDIA_DRM_CERTIFICATE_URL'),
    'drm_secret' => env('MEDIA_DRM_SECRET'),
    'drm_allowed_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('MEDIA_DRM_ALLOWED_HOSTS', ''))))),
];
