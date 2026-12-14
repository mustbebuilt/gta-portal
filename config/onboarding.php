<?php
return [
    'enabled' => env('GTA_STAGING_ONBOARDING_ENABLED', false),
    'production_enabled' => (bool) env('GTA_PRODUCTION_ONBOARDING_ENABLED', false),
    'expiry_minutes' => (int) env('GTA_ONBOARDING_EXPIRY_MINUTES', 60),
    'recipients' => array_values(array_filter(array_map('trim', explode(',', (string) env('GTA_STAGING_ONBOARDING_RECIPIENTS', ''))))),
];
