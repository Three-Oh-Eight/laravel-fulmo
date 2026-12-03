<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Forwarder
    |--------------------------------------------------------------------------
    |
    | enabled switches the tracker on: the beacon route, the inline loader
    | that injects track.js and its CSP source. The consent banner and its
    | routes do not depend on it (consent.enabled switches those). site
    | is the tag's data-site (host only, no scheme) and the only `s` a beacon
    | or consent-log POST may carry. track.js is injected only after the
    | visitor grants Analytics. With script_url null it is the copy this
    | package ships, served first-party at GET {prefix}/track.js with ?v=
    | and its content hash; set script_url (for example
    | https://fulmo.io/js/track.js) to inject an external track.js instead.
    |
    */

    'enabled' => (bool) env('FULMO_TRACKER_ENABLED', false),

    'site' => trim((string) env('FULMO_TRACKER_SITE', '')),

    'script_url' => null,

    /*
    |--------------------------------------------------------------------------
    | Script version
    |--------------------------------------------------------------------------
    |
    | Only for an external script_url; the bundled track.js is versioned by
    | its content hash and never asks Fulmo. Fulmo serves track.js with a
    | one year max-age, so the loader appends ?v= with the script's content
    | version, which Fulmo publishes as {"version":"..."} at the script URL
    | plus ".version" (or at url). The version is kept in the app cache for
    | ttl seconds and refreshed after the response, never inline; on a
    | failure the last known version stays, and without one (or after a
    | 404) the script URL is used bare. enabled false always uses the bare
    | script URL.
    |
    */

    'script_version' => [
        'enabled' => (bool) env('FULMO_SCRIPT_VERSION_ENABLED', true),

        'ttl' => 600,

        'url' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Routes
    |--------------------------------------------------------------------------
    |
    | prefix is where the beacon and config endpoints live, consent_prefix
    | the consent banner endpoints. without_middleware lists middleware to
    | strip from these routes (for example CSRF and cookie encryption).
    | A body above max_body_bytes is dropped, with a 413 when Content-Length
    | already says so. global_body_guard prepends that Content-Length check
    | to the global middleware stack, so an oversized Fulmo body is refused
    | before TrimStrings parses it; switch it off only if the app runs its
    | own guard.
    |
    */

    'routes' => [
        'prefix' => 'fulmo',

        'consent_prefix' => 'consent',

        'without_middleware' => [],

        'max_body_bytes' => 16384,

        'global_body_guard' => (bool) env('FULMO_GLOBAL_BODY_GUARD', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Rate limits
    |--------------------------------------------------------------------------
    |
    | Requests per minute: tracker_per_ip per address (an IPv6 /64 counts as
    | one), tracker_global for all visitors together; consent_log_per_ip and
    | consent_log the same for the public consent-log endpoint, kept below
    | what one forwarder run per minute can drain.
    |
    */

    'limits' => [
        'tracker_per_ip' => 120,

        'tracker_global' => 600,

        'consent_log_per_ip' => 20,

        'consent_log' => 100,

        'heatmap_per_ip' => 60,

        'heatmap_global' => 1200,

        'forms_per_ip' => 60,

        'forms_global' => 1200,

        'replay_per_ip' => 240,

        'replay_global' => 900,
    ],

    /*
    |--------------------------------------------------------------------------
    | Transport
    |--------------------------------------------------------------------------
    |
    | url is Fulmo's root (no trailing path); events are posted to
    | {url}/webhook/analytics and consent proofs to {url}/webhook/consent.
    | source_id is the X-Consent-Source Fulmo knows this app by
    | (^[a-z0-9-]{1,32}$) and secret the HMAC key Fulmo holds for that source.
    | With any of the three empty nothing is sent. timeout and
    | connect_timeout are seconds; after a transport failure the circuit
    | breaker pauses sending for circuit_breaker_seconds.
    |
    */

    'transport' => [
        'driver' => 'http',

        'url' => rtrim(trim((string) env('FULMO_CONSENT_URL', '')), '/'),

        'source_id' => trim((string) env('FULMO_CONSENT_SOURCE_ID', '')),

        'secret' => (string) env('FULMO_CONSENT_SECRET', ''),

        'timeout' => 3,

        // Seconds for a recording post (heatmap, forms, replay); a replay
        // snapshot chunk is far larger than a page view.
        'recording_timeout' => 15,

        'connect_timeout' => 2,

        'circuit_breaker_seconds' => 60,
    ],

    /*
    |--------------------------------------------------------------------------
    | Dispatch
    |--------------------------------------------------------------------------
    |
    | mode is queue, after_response (apps without a worker) or sync
    | (in-process). connection and queue are null for the application default.
    |
    */

    'dispatch' => [
        'mode' => 'queue',

        'connection' => null,

        'queue' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Consent
    |--------------------------------------------------------------------------
    |
    | enabled switches the consent side on: the banner bundle tag and the
    | consent config and consent-log routes, served whether the tracker is
    | on or not; false answers 404 there and renders no banner.
    | max_tier caps the consent tier a beacon may carry (0 to 2). categories
    | are the optional categories this site offers (a subset of a, sd, om,
    | dl, utm, mk; core is implied; not an array means all but mk) and
    | never_offered the ones that are never shown, whatever categories says.
    | proof is how consent proofs reach Fulmo: outbox keeps them in a table
    | (outbox_cap undelivered rows, then 503) and a scheduled command forwards
    | them, after_response sends them once the response is out. The
    | fulmo:forward-consent command takes batch rows at a time until nothing
    | is due or run_seconds have passed; a row is pruned retention_days after
    | it was forwarded or refused, and after pending_retention_days when it
    | was never delivered.
    | trusted_geo_headers name the request headers, set by a proxy you trust
    | (see TrustProxies), that carry the visitor's country (ISO 3166-1
    | alpha-2) and region (two-letter subdivision); region may be null.
    |
    | minimum_strategy is a floor under the regional consent strategy:
    | strict_optin, eu_standard, us_optout, notice_only or default (strictest
    | first). Every visitor gets the stricter of their regional strategy and
    | this floor; null keeps the regional rules alone. A controller
    | established in the EU/EEA is bound by its own cookie law for visitors
    | anywhere, so set eu_standard there. Any other value fails closed to
    | strict_optin.
    |
    | cookieless_visitor_hash is off by default, and then a tier 0 event
    | carries nothing that identifies the visitor. Turning it on sends the
    | visitor's IP address and user agent with every tier 0 event (no
    | consent) to Fulmo, which derives a daily rotating visitor hash from
    | them and discards them. That is personal data sent without consent:
    | only enable it with a legal basis for it and a privacy statement that
    | says so.
    |
    */

    'consent' => [
        'enabled' => (bool) env('FULMO_CONSENT_ENABLED', true),

        'max_tier' => 2,

        'minimum_strategy' => env('FULMO_CONSENT_MINIMUM_STRATEGY'),

        'categories' => ['a', 'om', 'dl'],

        'never_offered' => [],

        'proof' => 'outbox',

        'outbox_cap' => 50000,

        'batch' => 50,

        'run_seconds' => 45,

        'retention_days' => 30,

        'pending_retention_days' => 14,

        'trusted_geo_headers' => [
            'country' => 'CF-IPCountry',

            'region' => 'CF-Region-Code',
        ],

        'cookieless_visitor_hash' => (bool) env('FULMO_COOKIELESS_VISITOR_HASH', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Performance
    |--------------------------------------------------------------------------
    |
    | enabled forwards `perf` beacons (page speed: Core Web Vitals and their
    | parts) and tells track.js it may measure them (`collect.perf`). They are
    | only taken with Analytics consent (tier 1 or up), carry no session id,
    | tracker id, address or user agent, and every field is checked against a
    | whitelist. Off by default.
    |
    */

    'performance' => [
        'enabled' => (bool) env('FULMO_PERFORMANCE_ENABLED', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Recordings
    |--------------------------------------------------------------------------
    |
    | Heatmaps (POST {prefix}/hm), form analytics ({prefix}/fa) and session
    | replay ({prefix}/sr), each off by default and only with the tracker on.
    | A beacon is forwarded only when the visitor chose the `rec` category
    | (list it in consent.categories) together with Analytics, without GPC,
    | where the policy permits tier 2. Replay records the page text; inputs
    | are masked. max_body_bytes is each beacon's request body limit, with a
    | 413 when Content-Length already says more; heatmap_per_ip and the
    | other *_per_ip and *_global entries under limits are their own rate
    | limits, apart from the page views.
    |
    */

    'heatmap' => [
        'enabled' => (bool) env('FULMO_HEATMAP_ENABLED', false),

        'max_body_bytes' => 65536,
    ],

    'forms' => [
        'enabled' => (bool) env('FULMO_FORMS_ENABLED', false),

        'max_body_bytes' => 65536,
    ],

    'replay' => [
        'enabled' => (bool) env('FULMO_REPLAY_ENABLED', false),

        'max_body_bytes' => 1000000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Native apps
    |--------------------------------------------------------------------------
    |
    | POST {prefix}/app takes event batches from the Fulmo iOS and Android
    | SDKs (contract: Fulmo's docs/app-ingest.md) and forwards one event per
    | accepted app event, like the web beacon. Off by default, and only with
    | the tracker on; 404 otherwise. middleware is the host app's guard and
    | limiter for the route, for example ['auth:api', 'throttle:api']; the
    | authenticated user is used for access control only and never
    | forwarded. max_body_bytes caps the wire body and the decompressed
    | body, max_events the events per batch.
    |
    */

    'app' => [
        'enabled' => (bool) env('FULMO_APP_ENABLED', false),

        'middleware' => ['throttle:60,1'],

        'max_body_bytes' => 65536,

        'max_events' => 50,
    ],

    /*
    |--------------------------------------------------------------------------
    | Banner
    |--------------------------------------------------------------------------
    |
    | locale null follows the application locale. accent is a #rrggbb colour.
    | The URLs are the links shown in the banner; null hides the link.
    |
    */

    'banner' => [
        'locale' => null,

        'accent' => null,

        'privacy_url' => null,

        'imprint_url' => null,

        'forget_url' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | CSP nonce
    |--------------------------------------------------------------------------
    |
    | null, or a callable or class name resolved at render time that returns
    | the nonce for the current request.
    |
    */

    'csp_nonce' => null,

    /*
    |--------------------------------------------------------------------------
    | Excluded visitors
    |--------------------------------------------------------------------------
    |
    | resolver is null, or an invokable class name (resolved from the
    | container) or other callable, called once per request with the request
    | (type-hint Request); true excludes the visitor from measurement: no
    | track.js, performance or recording scripts, and their beacons are
    | dropped where the routes run with a session. The consent banner still
    | renders. Fulmo::excludeUsing() in a service provider does the same with
    | a closure and wins over this key; use this key when the config is cached.
    |
    */

    'exclude' => [
        'resolver' => null,
    ],

];
