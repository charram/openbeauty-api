<?php

return [
    'enabled' => env('CLINIC_PUSH_ENABLED', false),
    'vapid' => env('CLINIC_PUSH_VAPID_PUBLIC_KEY', ''),
    'firebase' => [
        'apiKey' => env('CLINIC_PUSH_FIREBASE_WEB_API_KEY', ''),
        'projectId' => env('CLINIC_PUSH_FIREBASE_PROJECT_ID', ''),
        'messagingSenderId' => env('CLINIC_PUSH_FIREBASE_SENDER_ID', ''),
        'appId' => env('CLINIC_PUSH_FIREBASE_WEB_APP_ID', ''),
    ],
];
