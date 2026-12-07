<?php
return [
    'host' => env('LIVEKIT_URL'),
    'api_key' => env('LIVEKIT_API_KEY'),
    'api_secret' => env('LIVEKIT_API_SECRET'),

    // The old way into a station: the store's shared password, from any device. Turn it off
    // (false) once every station opens from its secret link, or the link protects nothing.
    'station_password_login' => env('STATION_PASSWORD_LOGIN', true),

    // Two-way verification (UTC): from this moment on, a manager's present and talking time
    // counts only where a station reported them connected. Earlier time keeps the old rules.
    // Empty: never.
    'verify_from' => env('SCREENS_VERIFY_FROM', '2026-12-08 05:00:00'),
];
