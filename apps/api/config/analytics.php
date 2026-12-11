<?php

return [
    'allow_legacy_v1_anon_tokens' => (bool) env('ANALYTICS_ALLOW_LEGACY_V1_ANON_TOKENS', false),
    'anonymous_token_ttl_days' => (int) env('ANALYTICS_ANONYMOUS_TOKEN_TTL_DAYS', 90),
    'anonymous_token_grace_days' => (int) env('ANALYTICS_ANONYMOUS_TOKEN_GRACE_DAYS', 7),
    'raw_event_retention_days' => (int) env('ANALYTICS_RAW_EVENT_RETENTION_DAYS', 90),
];
