<?php
return [
    // The signed StationKiosk release (current.json + Install-StationKiosk.ps1, written by
    // kiosk/Sign-KioskRelease.ps1) that GET /kiosk/release and its installer serve.
    'releases_path' => env('KIOSK_RELEASES_PATH', base_path('kiosk/releases')),

    // A kit is online while its last heartbeat (every 60 s) is younger than this.
    'online_seconds' => 180,

    /*
     * Wi-Fi hardening (kit 2026.12.31.1 and later): the stores whose stations are told, in the
     * heartbeat's answer, to change three Wi-Fi adapter settings that make a link drop (no
     * power saving, lowest roaming, no preferred band). A station that is no longer named puts
     * its settings back. Store numbers, comma separated; `*` names every store. A trial on the
     * two stores whose stations kept dropping (Store 20 and Store 27, December 2026).
     */
    'wifi_harden_stores' => array_values(array_filter(array_map('trim', explode(',', (string) env('KIOSK_WIFI_HARDEN_STORES', '03795-00020,03795-00027'))))),
];
