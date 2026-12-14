<?php

return [
    'project_id' => env('FCM_PROJECT_ID'),
    'events' => filter_var(env('MOBILE_DOMAIN_EVENTS', false), FILTER_VALIDATE_BOOLEAN),
    'credentials' => env('FCM_CREDENTIALS'),
    'ca_bundle' => env('FCM_CA_BUNDLE'),
    'inbox' => filter_var(env('MOBILE_NOTIFICATIONS_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
    'enabled' => filter_var(env('FCM_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
];
