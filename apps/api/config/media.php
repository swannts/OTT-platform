<?php

return [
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
