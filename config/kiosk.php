<?php
return [
    // The signed StationKiosk release (current.json + Install-StationKiosk.ps1, written by
    // kiosk/Sign-KioskRelease.ps1) that GET /kiosk/release and its installer serve.
    'releases_path' => env('KIOSK_RELEASES_PATH', base_path('kiosk/releases')),

    // A kit is online while its last heartbeat (every 60 s) is younger than this.
    'online_seconds' => 180,
];
