<?php

return [
    'enabled' => env('ACCOUNT_ERASURE_ENABLED', false),
    // Off by default; prefer maintenance CLI to prevent races with user writes.
    'web_enabled' => env('ACCOUNT_ERASURE_WEB_ENABLED', false),
    // Security freshness window; this is not a data-retention period.
    'reauthentication_seconds' => 600,
    'controller_name' => env('PRIVACY_CONTROLLER_NAME'),
    'privacy_contact' => env('PRIVACY_CONTACT_EMAIL'),
    'retention_summary' => env('PRIVACY_RETENTION_SUMMARY'),
];
