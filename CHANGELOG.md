# Changelog

All notable changes to this package are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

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

[Unreleased]: https://github.com/Three-Oh-Eight/laravel-fulmo/compare/v0.1.3...HEAD
[0.1.3]: https://github.com/Three-Oh-Eight/laravel-fulmo/compare/v0.1.2...v0.1.3
[0.1.2]: https://github.com/Three-Oh-Eight/laravel-fulmo/compare/v0.1.1...v0.1.2
[0.1.1]: https://github.com/Three-Oh-Eight/laravel-fulmo/compare/v0.1.0...v0.1.1
[0.1.0]: https://github.com/Three-Oh-Eight/laravel-fulmo/releases/tag/v0.1.0
