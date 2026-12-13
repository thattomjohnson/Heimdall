<?php

return [
    // Which dashboard "/" renders for a user who hasn't picked one in the
    // Appearance panel: "glass" (heimdall-gusgato) or "classic" (upstream).
    // Both stay reachable at /glass and /classic either way.
    'dash' => env('GUSGATO_DASH', 'glass'),

    /*
    | Password reset by email (0.7.0). Offered only when mail is set up: the
    | Resend API key is MAIL_PASSWORD (Portainer env UI, never the repo); the
    | other MAIL_* values are plain settings in compose.yaml. The emailed link
    | starts with public_url, the address people open Heimdall on from outside
    | (e.g. the Cloudflare hostname); empty = the address the request came in on.
    */
    'password_reset' => [
        'enabled' => (bool) env('MAIL_PASSWORD'),
        'public_url' => env('GUSGATO_PUBLIC_URL'),
    ],

    /*
    | Live widget sources (Phase 7). Every value comes from the container's
    | environment (the Portainer stack env UI), never from the repo: this repo
    | is public, and the UniFi key and the calendar address are credentials.
    | A source with nothing set is simply "not set up" on the dashboard.
    */
    'feeds' => [
        // Time zone the widgets show times in (the LSIO image sets TZ).
        'timezone' => env('TZ', 'America/New_York'),

        'weather' => [
            'lat' => env('WEATHER_LAT'),
            'lon' => env('WEATHER_LON'),
            'url' => env('WEATHER_API_URL', 'https://api.open-meteo.com/v1/forecast'),
        ],

        'internet' => [
            // The UniFi gateway's local address.
            'url' => env('UNIFI_URL', 'https://192.168.1.1'),
            'site' => env('UNIFI_SITE', 'default'),
            // A view-only local API key (UniFi Network > Settings > Control Plane > Integrations).
            'api_key' => env('UNIFI_API_KEY'),
            // Fallback when the gateway refuses the key on its stats API:
            // a local, view-only admin account made for this dashboard.
            'username' => env('UNIFI_USERNAME'),
            'password' => env('UNIFI_PASSWORD'),
            // Gateways ship a self-signed certificate.
            'verify_tls' => (bool) env('UNIFI_VERIFY_TLS', false),
        ],

        'calendar' => [
            // Google Calendar > Settings > the calendar > "Secret address in iCal format".
            'ics_url' => env('CALENDAR_ICS_URL'),
            'days' => (int) env('CALENDAR_DAYS', 7),
        ],

        // 0.11.0: free space on a disk that a Beszel agent reports (DAS 1 on barad-dûr), read from
        // the Beszel hub with a read-only Beszel user that can see that system.
        'das' => [
            'url' => env('BESZEL_URL'),
            'email' => env('BESZEL_EMAIL'),
            'password' => env('BESZEL_PASSWORD'),
            'system' => env('BESZEL_SYSTEM', 'barad-dur'),
            // The agent's EXTRA_FILESYSTEMS entry, named with "__": /Volumes/DAS 1__DAS 1
            'filesystem' => env('BESZEL_FILESYSTEM', 'DAS 1'),
        ],

        // 0.11.1: Needs attention. Uptime Kuma monitors that are down (its /metrics, with an API
        // key) and containers that are unhealthy or stopped with an error, on each Portainer
        // (a read-only user's access token). A host left empty is skipped.
        'attention' => [
            'kuma' => [
                'url' => env('KUMA_URL'),
                'api_key' => env('KUMA_API_KEY'),
            ],
            'portainers' => [
                ['name' => 'barad-dûr', 'url' => env('PORTAINER_BARADDUR_URL'), 'api_key' => env('PORTAINER_BARADDUR_API_KEY')],
                ['name' => 'minas-tirith', 'url' => env('PORTAINER_MINASTIRITH_URL'), 'api_key' => env('PORTAINER_MINASTIRITH_API_KEY')],
                ['name' => 'isengard', 'url' => env('PORTAINER_ISENGARD_URL'), 'api_key' => env('PORTAINER_ISENGARD_API_KEY')],
            ],
            // Portainer ships a self-signed certificate.
            'verify_tls' => (bool) env('PORTAINER_VERIFY_TLS', false),
        ],
    ],
];
