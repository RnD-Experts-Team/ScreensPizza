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

    // Fact-based monitoring (UTC): from this moment on, present and talking are taken away only
    // where a station proved a fault (its page hidden, the manager's video or voice not arriving,
    // its speaker silent), never for a missing report. Earlier time keeps the rules above.
    // The default is the start of 2026-12-09 in the stores' clock (00:00 New York), so the whole
    // day of the switch counts with these rules; a station still on the old page takes nothing away
    // (no facts that day), so time before the new pages arrive is safe. Empty: never.
    'facts_from' => env('SCREENS_FACTS_FROM', '2026-12-09 05:00:00'),

    // From this moment on (UTC) the strict rules apply (ScreenUsageReport::strictFrom()):
    // present needs a station to confirm the manager's video arrives (or, on a station still on
    // the old page, that it shows the manager), and a face that never moves is not present;
    // talking is the manager's own speaking (page `speak` rows) while their audio arrives at the
    // station (st_hear, or st_online on an older station page) and its speaker is not proven
    // silent; the stations no longer judge voices. A day the manager's page sent no `speak` row
    // (an older page) keeps the fact rules for talking. Empty: never.
    // How long a manager's settled live-counter totals are reused (GET /usage/mine). 0: never.
    // How long a work day's report numbers that can still change are reused (ScreenUsageReport::cachedDay);
    // a day that can no longer change is kept a week. 0: never.
    'report_cache_seconds' => (int) env('SCREENS_REPORT_CACHE_SECONDS', 60),

    'settled_cache_seconds' => (int) env('SCREENS_SETTLED_CACHE_SECONDS', 20),

    'strict_from' => env('SCREENS_STRICT_FROM', '2026-12-15 05:00:00'),

    // The lowest speaker volume (percent) a station counts as audible. Decided at the station
    // (b-dashboard MIN_AUDIBLE_LEVEL, the kit's endpoint level); kept here for docs and tests.
    'min_volume' => (int) env('SCREENS_MIN_VOLUME', 30),

    // Drive-thru permission (pizzasys, held globally, no role). Its holders, and only they, get
    // the Drive Thru. On the other stations they get timed visits (ScreenVisitController): their
    // own LiveKit identity, so they never kick a manager or each other, cut off at the deadline.
    // Super admins hold every permission but keep the untimed Screens.
    'drive_thru_permission' => 'drive thru',

    // A visit lasts this long, in minutes.
    'visit_minutes' => (int) env('SCREENS_VISIT_MINUTES', 10),
    // Each extension adds this many minutes to the deadline.
    'visit_extend_minutes' => (int) env('SCREENS_VISIT_EXTEND_MINUTES', 5),
    // An extension is allowed only in the last this-many seconds before the deadline, so it
    // can't be pressed ahead of time to stack up: one per period, as each one runs out.
    'visit_extend_window_seconds' => (int) env('SCREENS_VISIT_EXTEND_WINDOW_SECONDS', 60),
];
