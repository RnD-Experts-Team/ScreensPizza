<?php
return [
    'host' => env('LIVEKIT_URL'),
    'api_key' => env('LIVEKIT_API_KEY'),
    'api_secret' => env('LIVEKIT_API_SECRET'),

    // The old way into a station: the store's shared password, from any device. Turn it off
    // (false) once every station opens from its secret link, or the link protects nothing.
    'station_password_login' => env('STATION_PASSWORD_LOGIN', true),
];
