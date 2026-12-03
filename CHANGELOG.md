# Changelog

All notable changes to this package are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.10.0] - 2026-12-03

### Changed

- Tier 0 page views now carry `utm_source`, `utm_medium` and `utm_campaign`: `EventBuilder` keeps those three at every tier, while `utm_term` and `utm_content` stay tier 2 only.
- Consent banner copy (en, nl, de, fr) updated to match the UTM change.
- Vendored `fulmo-track.min.js` replaced with Fulmo's 2026-12-03 build (2.0.0, 18874 bytes), which sends the same UTM fields.

## [0.9.0] - 2026-12-03

### Added

- `ThreeOhEight\Fulmo\FulmoApplicationServiceProvider`, the base of the app's own `App\Providers\FulmoServiceProvider` (Horizon's gate pattern): its `boot()` hands `protected function exclude(Request $request): bool` to `Fulmo::excludeUsing()`, and the default returns `false`, so each site overrides only that method. `boot()` calls `excludeUsing()` only when a subclass overrides `exclude()`, so an unmodified published provider does not replace a configured `exclude.resolver`.
- `php artisan fulmo:provider` writes `app/Providers/FulmoServiceProvider.php` from `stubs/FulmoServiceProvider.stub` in the app's namespace and registers it in `bootstrap/providers.php`; an existing file is kept unless `--force`. The publish tag `fulmo-provider` copies the stub only.
- README: the provider leads `## Excluding visitors`, with `Fulmo::excludeUsing()` and `exclude.resolver` as alternatives, and a note that a callback receives the request only through a parameter type-hinted `Request` or named `$request`.

## [0.8.0] - 2026-12-03

### Added

- Excluding visitors from measurement, for example a site's own staff: `Fulmo::excludeUsing(?Closure $callback)` (the callback gets the request through the container; `null` removes it) and the config key `exclude.resolver` (an invokable class name, for cached configs; the closure wins). `Fulmo::excluded(?Request $request = null)` answers once per request (memoized on the request attribute `Fulmo::EXCLUDED_ATTRIBUTE`, a throwing resolver is not caught, a non-callable `exclude.resolver` throws), and `Fulmo::shouldTrack()` is `trackerEnabled()` and not `excluded()`.
- `DropExcludedVisitors` middleware, last on `POST {prefix}/e`, `{prefix}/app` and `{prefix}/hm|fa|sr`: 204 and nothing forwarded for an excluded visitor. It sees a user only where those routes run with a session or a guard. The consent routes and the script `GET`s are untouched.

### Changed

- The scripts component renders the inline loader (track.js, `data-perf`, recording scripts) only while `Fulmo::shouldTrack()`; the consent bundle still depends on `consent.enabled` alone. Without an exclusion resolver the output is unchanged.

## [0.7.1] - 2026-11-30

### Added

- Ships the app ingest JSON Schemas in `resources/schemas/app-ingest/` (batch, headers, `response-accepted`, `response-error`, `forwarded-event`, plus valid and invalid examples), byte-identical copies of Fulmo's `docs/schemas/app-ingest/`.

### Changed

- `POST {prefix}/app` is always a JSON API route: the new `ExpectsJson` middleware sets `Accept: application/json` after the 404 check and before `app.middleware`, and the service provider prepends it to the middleware priority, so the host's `Authenticate` (or limiter) cannot be sorted ahead of it, also inside a middleware group. A guard that redirects guests to a login page answers 401 JSON there instead of a 302, without `shouldRenderJsonWhen()` in the host's `bootstrap/app.php`. Other routes are unaffected.
- `EnsureEnabled` now runs before the host middleware in the priority list, so a disabled app route answers 404 also inside middleware groups, before any host `Authenticate` or limiter can answer 401 or 429.

### Tests

- `SwiftWireFixtureTest`: the Swift SDK's recorded wire batches (`tests/fixtures/sdk-wire/swift/`: tier 0, tier 1, gzip) are posted to `POST {prefix}/app` and checked against the contract.
- `KotlinWireFixtureTest`: the Kotlin SDK's recorded wire batches (`tests/fixtures/sdk-wire/kotlin/`: tier 0, tier 1, gzip) are posted to `POST {prefix}/app` and checked against the contract.
- Schema checks (`opis/json-schema`, dev only, helper `assertMatchesAppSchema()`): the shipped examples, the Swift wire bodies and headers, and in `AppIngestTest` and `SwiftWireFixtureTest` every 202 body, JSON error body and queued forwarded event.

## [0.7.0] - 2026-11-30

### Added

- `POST {prefix}/app` (route `fulmo.app`, `AppEventController`): native app event batches from the Fulmo iOS and Android SDKs, per Fulmo's `docs/app-ingest.md` v1. Off by default (`app.enabled`, `FULMO_APP_ENABLED`), 404 while the tracker is off; then the host middleware in `app.middleware` (default `['throttle:60,1']`). Batches up to `app.max_events` (50) and `app.max_body_bytes` (65536, wire and gzip-decompressed). The tier comes from the app's consent claim through `ConsentFlags`, never from the app; one `ForwardEvent` per accepted event with `platform`, `app_version` and `app_build`, delivery id `sha256(principal|batch id|index)`.
- `Fulmo::appEnabled()`, `Fulmo::appMiddleware()`, `EnsureEnabled::APP`; the global body guard covers `{prefix}/app`.

### Changed

- `EventBuilder::evt()` and `EventBuilder::cookielessVisitor()` are public and `MAX_PAST_MS` / `MAX_FUTURE_MS` public constants, shared with the app ingest; web behaviour is unchanged.
- `ForwardEvent::deliver()` holds the `dispatch.mode` handling (queue, after response, sync) for both the web beacon and the app ingest.

## [0.6.2] - 2026-11-30

### Changed

- Re-vendored `fulmo-track.min.js`, `fulmo-heatmap.min.js`, `fulmo-forms.min.js` and `fulmo-replay.min.js` from Fulmo (built 2026-11-30): the recording scripts no longer start in a bot browser. `public/VERSION` updated.
- `POST {prefix}/hm`, `{prefix}/fa` and `{prefix}/sr` drop a beacon flagged `is_bot: true` (the page-view flag) instead of forwarding it, still answering 204.

## [0.6.1] - 2026-11-29

### Added

- The package ships Fulmo's `track.js` (`public/fulmo-track.min.js`, Fulmo's `public/js/dist/track.min.js`, recorded in `public/VERSION`) and serves it first-party at `GET {prefix}/track.js` (route `fulmo.track`, 404 while the tracker is off), with the same `?v=` caching as `perf.js` and the recording scripts: a year as immutable under its own content hash, five minutes otherwise. It is not published; nothing to republish after an upgrade.
- `Fulmo::usesBundledTracker()`.
- One call for every Fulmo script: `<x-fulmo::scripts />`, `@fulmoScripts` or `Fulmo::scripts()`. It renders the consent bundle and one inline loader; the config decides which features load (tracker, performance, heatmap, forms, replay), the visitor's consent decides when. Rendered once per request (`Fulmo::claimScripts()`), so a second call renders nothing, and the loader injects each script at most once per page (`window.FulmoLoader`).
- The consent bundle is served by the package at `GET {consent_prefix}/consent.js` (route `fulmo.consent.script`, 404 while `consent.enabled` is off) with the same `?v=` caching as `track.js`, so `composer update` alone ships a new bundle; nothing has to be published.
- `Fulmo::recordingScriptUrls()`: the versioned URL of every enabled recording script, keyed by feature.

### Changed

- `script_url` defaults to `null`, which injects the bundled `track.js` as `/{prefix}/track.js?v={first 12 hex of its sha256}` (`Fulmo::trackerScriptUrl()`); `null` or an empty value no longer hides the loader, `enabled` and `site` decide that. Set `script_url` (for example `https://fulmo.io/js/track.js`) to keep injecting an external `track.js`, versioned through `script_version` as before. A published config with `'script_url' => 'https://fulmo.io/js/track.js'` keeps the old behaviour until you set it to `null`.
- `script_version` only applies to an external `script_url`; the bundled copy is never looked up on Fulmo.
- `Fulmo::cspSources('script-src')` is empty for the bundled `track.js` (`'self'` covers it) and still the exact external URL otherwise.
- The vendored consent bundle and `track.js` (Fulmo commit e7f8796) follow the Fulmo `/forget` flow: the forget link carries `return=` (the current path) and `host=` (the current hostname) instead of opening a new tab, so Fulmo sends the visitor back to the site after a confirmed delete.
- On a matching `fulmo_forgotten` URL parameter the tracker resets its local storage and the consent cookie, then shows a one-time "deleted" notice (the built-in `forgotten_notice` string; the package sends no key for it).
- `Fulmo::consentScriptUrl()` is `/{consent_prefix}/consent.js?v={first 12 hex of the vendored bundle's sha256}` instead of the published `/vendor/fulmo/fulmo-consent.min.js`, which went stale whenever a site upgraded without republishing.
- The recording scripts (heatmap, forms, replay) are no longer rendered as `<script type="text/plain" data-consent="a rec" src=...>` tags activated by the banner: the inline loader injects them once Analytics and Recordings are granted, so no gated `src` appears in the page and nothing can fetch it twice or early. Revoking still goes through `fulmo:consent:cleared`.

### Deprecated

- `<x-fulmo::tracker />`: use `<x-fulmo::scripts />`. It renders the same tags under the same once-per-request guard, so existing layouts keep working.
- The `fulmo-assets` publish tag and `Fulmo::CONSENT_SCRIPT_PATH`: a published `public/vendor/fulmo` copy is no longer referenced and can be deleted. The tag still publishes, so an existing deploy step does not fail.

## [0.6.0] - 2026-11-29

### Added

- `fulmo-forwarder.consent.minimum_strategy` (env `FULMO_CONSENT_MINIMUM_STRATEGY`, default `null`): a floor under the regional consent strategy, strictness `strict_optin > eu_standard > us_optout > notice_only > default`. `ConsentStrategy::resolve()` returns the stricter of the regional strategy (now `ConsentStrategy::regional()`) and the floor, so the consent config, the default tier, the flags and the beacons all follow it, while `country`, `state`, `region` and `lawLabel` stay the visitor's. An invalid value fails closed to `strict_optin`. Set `eu_standard` for a controller established in the EU/EEA.
- `ConsentStrategy::minimum()`, `strictness()`, `atLeast()` and `requiresConsent()`.

### Changed

- The EU outermost regions with their own ISO code (GP, MQ, GF, RE, YT, MF) and Åland (AX) resolve to `eu_standard` and the `EU` region instead of the default strategy, and `CookieLaw::NAMES` names their law (the French rule, for AX the Finnish one). BL and PM are unchanged (not EU territory).
- The consent config's `requireConsent` follows the effective strategy (true for `strict_optin` and `eu_standard`) instead of the `EU` region; without a floor the answer is unchanged.

### Fixed

- An exit's `exit_url` and every event prop holding a URL (the `href` of an outbound or download click, a `url` key, any value starting with `scheme://` or `//`, or with `http:`, `https:`, `ftp:`, `mailto:`, `tel:`, `javascript:` or `data:`, case-insensitive) are reduced to `scheme://host[:port]path` by the referrer rule, so no query, fragment or userinfo is forwarded; a same-site path is cut at its first `?` or `#`, and a URL that cannot be reduced (any scheme but http(s)) is left out. Other values with a colon (`label: x`, `10:30`, `note:abc`) are kept as sent.
- The memoised visitor geo is recomputed when the geo header values, `REMOTE_ADDR` or proxy trust change on the same request, not only the configured header names.

## [0.5.3] - 2026-11-29

### Fixed

- A beacon's `ref` (and a 404's `referrer_origin`) is forwarded as `scheme://host[:port]path` only, by the same rules as Fulmo's source webhook: query, fragment and userinfo are dropped, the scheme and host are lowercased, a port loses its leading zeros, and anything that is not a plain ASCII `http` or `https` URL is sent as an empty referrer.
- A beacon's `path`, on page events and `perf` beacons, is cut at its first `?` or `#` before the 1024 character cut, so it never carries a query string or fragment.
- A tier 0 `exit` beacon is dropped instead of being forwarded as a `load`, which counted an extra page view (for example when a visitor withdrew consent and then left the page). Tier 0 `load` and `404` beacons are forwarded as before.

## [0.5.2] - 2026-11-29

### Fixed

- `POST {prefix}/sr` forwards a replay end chunk (`is_end` true) with an empty `events` list, so Fulmo can complete the session from the tracker's own end flag. A replay chunk that is not the end, and an empty heatmap or form analytics body, are still dropped.
- The `rec` banner copy in all four languages now says that what visitors type into form fields is never recorded, instead of claiming nothing they type is recorded.
- The vendored consent, heatmap and replay bundles are rebuilt: replay sends its end flag on `visibilitychange` and page end and masks `contenteditable` content, heatmap sends no text for editable, input or masked elements, and the CMP bridge writes `rec=0` so a CMP never grants recordings.
- The tier 1 and up `url` of a beacon no longer carries its `#fragment`, nor any `utm_*` query key unless the `utm` category is granted; other query keys are kept. The `qs` UTM keys now also need the `utm` flag, not only tier 2.
- An `exit` event carries `exit_url` only when the `om` (outbound) category is granted, and `exit_reason` only as one of track.js's triggers (`pagehide`, `visibilityhidden`, `beforeunload`, `unload`), otherwise as an empty string.

## [0.5.1] - 2026-11-28

### Added

- `transport.recording_timeout` (default `15` seconds, read with a code default so a published config needs no change): the request timeout for recordings. Events and proofs keep `transport.timeout`.
- Recordings have their own circuit breaker per kind (`hm`, `fa`, `sr`), so a failing recording no longer pauses page views and consent proofs.
- The bundled `fulmo-replay.min.js` packs large events (`@rrweb/packer`, `fflate`), sends the first snapshot by `fetch`, stops recording for the page on a 413 and retries once on a 429, a 5xx or a network error.

### Changed

- Replay events may be packed strings (replay only). A string event on a heatmap or form analytics body is still dropped.
- `POST {prefix}/sr` answers 413 instead of 204 when a recording exceeds Fulmo's body cap. The consent check runs first, so a refused consent is still a silent 204.
- Defaults `limits.replay_per_ip` 240 (was 30) and `limits.replay_global` 900 (was 600).
- In `sync` dispatch mode a failed delivery is logged once a minute instead of being released to the queue.
- The oversize warning is throttled.

### Upgrade

- Apps with a published config keep their old limits (30 and 600) until they change `limits.replay_per_ip` and `limits.replay_global`. Add `transport.recording_timeout` to a published config to change the 15 seconds.

## [0.5.0] - 2026-11-28

### Added

- Recordings: heatmaps (`POST {prefix}/hm`), form analytics (`{prefix}/fa`) and session replay (`{prefix}/sr`), each off by default (`FULMO_HEATMAP_ENABLED`, `FULMO_FORMS_ENABLED`, `FULMO_REPLAY_ENABLED`) with its own body limit (`heatmap`, `forms`, `replay` `max_body_bytes`) and rate limits (`limits.*_per_ip`, `limits.*_global`). Forwarded to Fulmo through `Contracts\RecordingTransport` and the `ForwardRecording` job; `Fulmo::transportUsing()` takes an optional third closure.
- The `rec` consent category (list it in `consent.categories`; offered only while at least one recording is switched on): explicit choice, requires Analytics, never on by default, off under GPC. The grant is re-checked by Fulmo.
- Script routes `GET {prefix}/heatmap.js`, `{prefix}/forms.js` and `{prefix}/replay.js` serving the vendored scripts (rrweb included, see `public/THIRD_PARTY_LICENSES.md`); `<x-fulmo::tracker />` renders them as consent gated tags for each enabled feature.
- `routes.global_body_guard` (`FULMO_GLOBAL_BODY_GUARD`, default `true`): `GuardFulmoBodySize` is prepended to the global middleware stack.

### Changed

- An oversized request body that arrives without a `Content-Length` header is now answered with 413 on the tracker, consent-log and recording routes, where 0.4.0 answered 204. The global body guard `routes.global_body_guard` (default on) rejects oversized bodies before the framework parses them, so apps can remove their own guard.

### Fixed

- An oversized Fulmo body is rejected by `Content-Length` before `TrimStrings` parses it.
- The consent-log endpoint answers 204 when building the consent record throws.

## [0.4.0] - 2026-11-28

### Added

- `Fulmo::trackerScriptUrl()`: `script_url` with `?v=` and `track.js`'s content version as Fulmo publishes it at `{script_url}.version` (`{"version":"..."}`), so a changed `track.js` is fetched at once despite its one year max-age, without a package release.
- `ThreeOhEight\Fulmo\Tracker\ScriptVersion`: reads the version from the app cache only and refreshes it after the response (`defer()`), behind a cache lock, with a 2 second timeout. A failure keeps the last known version and retries within a minute; a 404 means no version for one `ttl`; without a known version the URL stays bare. Rendering never waits for Fulmo.
- `script_version.enabled` (`FULMO_SCRIPT_VERSION_ENABLED`, default `true`), `script_version.ttl` (default `600`) and `script_version.url` (default `null`, derived from `script_url`). A published config file needs no change: the new top-level key comes from the package defaults.

### Changed

- `<x-fulmo::tracker />` injects `Fulmo::trackerScriptUrl()` instead of the bare `script_url`. `Fulmo::scriptUrl()` and `Fulmo::cspSources()` are unchanged. A published `fulmo-views` copy needs `var scriptUrl = @js($fulmo->trackerScriptUrl());`.
- Existing sites only need `composer update three_oh_eight/laravel-fulmo`; until Fulmo publishes the version source the URL stays bare, as before.

## [0.3.0] - 2026-11-28

### Added

- `GET {consent_prefix}/config` and `GET {prefix}/config` carry a top-level `lawLabel` for 29 EEA countries (Estonia excluded, it has no national cookie act): the banner sentence naming the national cookie law (`Van toepassing: Telecommunicatiewet en de AVG`), in the banner locale. It is omitted for an unknown or non-EEA country, and the bundle then keeps showing the strategy text.
- `ThreeOhEight\Fulmo\Consent\CookieLaw`: the national cookie law name per EEA country (`NAMES`) and `CookieLaw::label($country, $locale)`.
- `law_template` in `fulmo::consent_banner` (en, nl, de, fr), with a `:law` placeholder.

### Changed

- The vendored consent bundle (`public/fulmo-consent.min.js`) shows `lawLabel` on the location line when the config carries one. Republish the assets (`php artisan vendor:publish --tag=fulmo-assets --force`).

## [0.2.1] - 2026-11-28

### Added

- `Fulmo::consentScriptUrl()`: the consent bundle URL with `?v=` and the content version (first 12 hex characters of the sha256) of the copy published in the public path; without a published copy, the bare URL.
- `Fulmo::assetVersion($path)`: a file's content version, memoized per process, `null` for a missing file.

### Changed

- `<x-fulmo::tracker />` renders the consent bundle tag from `Fulmo::consentScriptUrl()`, so the src changes whenever the published bundle's content changes and CDNs and browsers fetch a new release at once instead of keeping the old bundle for the static-file cache lifetime.
- `Fulmo::performanceScriptUrl()` and `data-perf` carry `?v=` with the vendored module's content version.
- `GET {prefix}/perf.js` answers `Cache-Control: public, max-age=31536000, immutable` when `?v=` matches the module's content version, and `public, max-age=300` without it or with another version (was `public, max-age=3600` for every request).
- Republish the assets after upgrading so the published bundle, and with it the URL, is current: `php artisan vendor:publish --tag=fulmo-assets --force`. A published `fulmo-views` copy of the component needs `src="{{ $fulmo->consentScriptUrl() }}"` on the bundle tag.

## [0.2.0] - 2026-11-27

### Added

- Performance monitoring: the beacon route accepts `type: "perf"` events with Core Web Vitals (`ttfb`, `fcp`, `lcp`, `inp`, `cls`), their timing parts and, optionally, attribution fields (LCP element and resource, INP target and event type, CLS source, the slowest scripts of a long animation frame). Every field is validated by `ThreeOhEight\Fulmo\Events\PerformanceFields`: an invalid or out of range field is dropped, never clamped, and an event without any metric is dropped as a whole.
- `performance.enabled` (`FULMO_PERFORMANCE_ENABLED`, default `false`): the switch. While it is off, or at consent tier 0, a `perf` beacon is answered with 204 and nothing is forwarded; it is not turned into a `load` event.
- The consent config `collect` block gains `perf`, true only when the switch is on and the visitor granted the Analytics category.
- A performance event never carries `sid`, `tid`, `ip`, `ua` or a visitor hash, also with `consent.cookieless_visitor_hash` on.
- `GET {prefix}/perf.js` (route `fulmo.perf`) serves the vendored performance module `public/fulmo-perf.min.js` while `enabled` and `performance.enabled` are both on, 404 otherwise. `Fulmo::performanceEnabled()` and `Fulmo::performanceScriptUrl()` expose the switch and the URL.
- `<x-fulmo::tracker />` sets `data-perf` on the injected track.js tag while `performance.enabled` is on; with it off the output is unchanged. track.js loads the module only when the Analytics grant was stored before the page started loading.
- README section "Performance monitoring" with the wire contract of every field.

### Changed

- `collect` in the `GET {prefix}/config` and `GET {consent_prefix}/config` answers has a new key, `perf`. A client that compares the block exactly needs to expect it.
- The vendored consent bundle (`public/fulmo-consent.min.js`) is the current Fulmo build; it adds `window.FulmoConsent.grantedAtLoad()`, which track.js reads before it loads the performance module. Republish the assets (`php artisan vendor:publish --tag=fulmo-assets --force`).
- Turn the switch on only after your privacy statement describes the measurement.

## [0.1.3] - 2026-11-27

### Changed

- The vendored consent bundle (`public/fulmo-consent.min.js`) is the current Fulmo build. The banner's forget link now follows `banner.forget_url` instead of a hard-coded Fulmo address, and carries the site as `domain` and, when the visitor has a tracker id, that id as `id`. `window.FulmoConsent.forgetUrl()` returns the same URL for a link on the host's own pages (`""` when the link is hidden).
- The bundle no longer creates or stores a tracker id (`fulmo_tid` in localStorage) before the visitor has consented; only `track.js` creates one, from consent tier 1. A consent proof made before that, such as a "reject all", is sent and stored without a tracker id.
- Republish the assets after upgrading: `php artisan vendor:publish --tag=fulmo-assets --force`.

## [0.1.2] - 2026-11-27

### Added

- `consent.cookieless_visitor_hash` (`FULMO_COOKIELESS_VISITOR_HASH`, default `false`): opt-in that adds the visitor's `ip` and `ua` to tier 0 events so Fulmo can derive a daily rotating visitor hash. This sends personal data without consent; enable it only with a legal basis and a matching privacy statement.

### Changed

- Tier 0 events (no consent) no longer carry the visitor's `ip` and `ua` by default, so they hold nothing that identifies the visitor and Fulmo computes no visitor hash for them. To restore the 0.1.1 behaviour, set `FULMO_COOKIELESS_VISITOR_HASH=true` (or `consent.cookieless_visitor_hash` to `true`). Events at tier 1 and 2 never carry `ip` or `ua`, as before.

## [0.1.1] - 2026-11-27

### Added

- `consent.enabled` (`FULMO_CONSENT_ENABLED`, default `true`) and `Fulmo::consentEnabled()`: switches the consent banner bundle tag and the `consent/config` and `consent/consent-log` routes off (404) when false.

### Fixed

- `enabled` (`FULMO_TRACKER_ENABLED`) gated all four routes and the whole `<x-fulmo::tracker />` component. As in the apps the package was ported from, it now switches the tracker only (the `{prefix}/e` beacon, the inline loader and `Fulmo::cspSources()`); the consent banner and its routes are served with the tracker off, and `GET {prefix}/config` answers while the tracker or the consent side is on.

## [0.1.0] - 2026-11-27

### Added

- `Fulmo::routes()` registering four routes: the tracker beacon (`fulmo.event`), the tracker config (`fulmo.config`), the consent banner config (`fulmo.consent.config`) and the consent proof endpoint (`fulmo.consent.log`), with configurable prefixes, strippable middleware, body size limit and rate limiters.
- Three dispatch modes: `queue`, `after_response` and `sync`. Queued jobs are encrypted with `ShouldBeEncrypted`.
- Signed HTTP transport with the `X-Consent-Source`, `X-Webhook-Id`, `X-Webhook-Timestamp` and `X-Webhook-Signature` headers, one event per delivery, retries with a stable delivery id (4 tries, 30/120/600 s), `Retry-After` handling for 429 and a cache-based circuit breaker.
- Consent tier resolution from the `fulmo_consent` cookie and trusted-proxy geo headers, failing closed to the strictest regime.
- Consent proof outbox with a capacity cap, the `fulmo:forward-consent` command with exponential backoff, a prunable `ConsentOutbox` model and a publish-only migration; an `after_response` proof mode as an alternative.
- `<x-fulmo::tracker />` Blade component that loads `track.js` only after the Analytics grant, with a CSP nonce hook (`csp_nonce`) and `Fulmo::cspSources()`.
- Consent banner bundle and texts in English, Dutch, German and French.
- Publish tags `fulmo-config`, `fulmo-assets`, `fulmo-migrations`, `fulmo-lang` and `fulmo-views`.
- Custom transports through the `EventTransport` and `ConsentProofTransport` contracts, `Fulmo::transportUsing()` and plain container bindings, with `TransportResult` as the outcome type.

[Unreleased]: https://github.com/Three-Oh-Eight/laravel-fulmo/compare/v0.10.0...HEAD
[0.10.0]: https://github.com/Three-Oh-Eight/laravel-fulmo/compare/v0.9.0...v0.10.0
[0.9.0]: https://github.com/Three-Oh-Eight/laravel-fulmo/compare/v0.8.0...v0.9.0
[0.8.0]: https://github.com/Three-Oh-Eight/laravel-fulmo/compare/v0.7.1...v0.8.0
[0.7.1]: https://github.com/Three-Oh-Eight/laravel-fulmo/compare/v0.7.0...v0.7.1
[0.7.0]: https://github.com/Three-Oh-Eight/laravel-fulmo/compare/v0.6.2...v0.7.0
[0.6.2]: https://github.com/Three-Oh-Eight/laravel-fulmo/compare/v0.6.1...v0.6.2
[0.6.1]: https://github.com/Three-Oh-Eight/laravel-fulmo/compare/v0.6.0...v0.6.1
[0.6.0]: https://github.com/Three-Oh-Eight/laravel-fulmo/compare/v0.5.3...v0.6.0
[0.5.3]: https://github.com/Three-Oh-Eight/laravel-fulmo/compare/v0.5.2...v0.5.3
[0.5.2]: https://github.com/Three-Oh-Eight/laravel-fulmo/compare/v0.5.1...v0.5.2
[0.5.1]: https://github.com/Three-Oh-Eight/laravel-fulmo/compare/v0.5.0...v0.5.1
[0.5.0]: https://github.com/Three-Oh-Eight/laravel-fulmo/compare/v0.4.0...v0.5.0
[0.4.0]: https://github.com/Three-Oh-Eight/laravel-fulmo/compare/v0.3.0...v0.4.0
[0.3.0]: https://github.com/Three-Oh-Eight/laravel-fulmo/compare/v0.2.1...v0.3.0
[0.2.1]: https://github.com/Three-Oh-Eight/laravel-fulmo/compare/v0.2.0...v0.2.1
[0.2.0]: https://github.com/Three-Oh-Eight/laravel-fulmo/compare/v0.1.3...v0.2.0
[0.1.3]: https://github.com/Three-Oh-Eight/laravel-fulmo/compare/v0.1.2...v0.1.3
[0.1.2]: https://github.com/Three-Oh-Eight/laravel-fulmo/compare/v0.1.1...v0.1.2
[0.1.1]: https://github.com/Three-Oh-Eight/laravel-fulmo/compare/v0.1.0...v0.1.1
[0.1.0]: https://github.com/Three-Oh-Eight/laravel-fulmo/releases/tag/v0.1.0
