<?php

return [
    'enabled' => env('APP_ENV', 'production') === 'staging',

    'auth' => [
        'username' => env('STAGING_ACCESS_USERNAME'),
        'password' => env('STAGING_ACCESS_PASSWORD'),
    ],

    'database' => [
        'host' => env('STAGING_ALLOWED_DB_HOST'),
        'name' => env('STAGING_ALLOWED_DB_NAME'),
        'username' => env('STAGING_ALLOWED_DB_USERNAME'),
    ],

    'mail' => [
        'host' => env('STAGING_MAIL_HOST'),
        'sink' => env('STAGING_MAIL_SINK'),
    ],

    'integrations' => [
        'external_calendars' => false,
        'google_calendar' => false,
        'telegram' => false,
        'guest_reporting' => false,
        'newsletter' => false,
    ],
];
