{{--
    <x-fulmo::scripts /> (or @fulmoScripts, or Fulmo::scripts()): every Fulmo
    script for the <head> of a visitor layout, from one call. Rendered once
    per request: a second call (or the deprecated <x-fulmo::tracker />
    beside it) renders nothing (Fulmo::claimScripts()).

    Every file is served by this package's own routes with ?v= and its
    content hash, cached for a year as immutable under that version, so
    `composer update` alone ships new JavaScript; nothing has to be published.

    1. The consent bundle (GET {consent_prefix}/consent.js), while the consent
       side is on (consent.enabled), whether the tracker is on or not. It boots
       itself from the consent config route, whose answer follows the
       visitor's geo (ConsentStrategy).

    2. The inline loader, while the tracker is on (enabled, plus a site) and
       the visitor is not excluded (Fulmo::shouldTrack(), Fulmo::excludeUsing()
       or exclude.resolver); an excluded visitor still gets the bundle. It
       waits for the bundle, so without the bundle it injects nothing, and
       before a choice it injects only what the strategy default allows.
       The bundle reports a choice through FulmoConsent.onConsent on every
       page: the stored one, else its strategy default (`a` on for bannerType
       optout and none, off for optin and optin_strict).

       - track.js (GET {prefix}/track.js, or an external script_url) once the
         Analytics (`a`) category is on, with data-base pointing at this
         origin so its config and beacons stay first-party, and with this
         script's nonce. track.js keeps a session id in localStorage
         (fulmo_sid) and sends a load beacon, so it is never a plain
         <script src> tag. A rejection stops it: it re-reads the consent cookie
         (fulmoTrackerConsent.set) and its storage keys go. With
         performance.enabled on, the tag carries data-perf (GET {prefix}/perf.js);
         track.js loads that module only when FulmoConsent.grantedAtLoad() is
         true, so a grant made on this page starts measuring on the next view.
       - Each recording script that is switched on (heatmap, forms, replay:
         the tracker plus its enabled switch; GET {prefix}/heatmap.js|forms.js|replay.js)
         once Analytics and Recordings (`a` and `rec`) are both on. A revoke
         is handled by the scripts themselves (fulmo:consent:cleared). A
         feature that is off appears nowhere on the page, and no recording
         src appears in the HTML, so nothing can fetch it before consent.

       Every script is injected at most once per page, whatever the number
       of grants or loader copies (window.FulmoLoader).

    Both tags carry the nonce from fulmo-forwarder.csp_nonce, and every
    injected script the loader's nonce.
--}}
@php($fulmo = app(\ThreeOhEight\Fulmo\Fulmo::class))
@if (($fulmo->consentEnabled() || $fulmo->shouldTrack()) && $fulmo->claimScripts())
    @php($fulmoNonce = $fulmo->cspNonce())
    @if ($fulmo->consentEnabled())
        <script src="{{ $fulmo->consentScriptUrl() }}" defer data-site="{{ $fulmo->site() }}" data-base="{{ $fulmo->consentBase() }}" data-auto @if ($fulmoNonce) nonce="{{ $fulmoNonce }}" @endif></script>
    @endif
    @if ($fulmo->shouldTrack())
        @php($fulmoPerf = $fulmo->performanceScriptUrl())
        <script data-fulmo-tracker @if ($fulmoNonce) nonce="{{ $fulmoNonce }}" @endif>
            (function () {
                if (window.FulmoLoader) return;
                window.FulmoLoader = true;

                var scriptUrl = @js($fulmo->trackerScriptUrl());
                var site = @js($fulmo->site());
                var base = @js($fulmo->trackerBase());
                @if ($fulmoPerf !== null)
                var perf = @js($fulmoPerf);
                @endif
                var recordings = @js((object) $fulmo->recordingScriptUrls());
                var nonce = document.currentScript ? document.currentScript.nonce : '';
                var injected = {};
                var loaded = false;
                var granted = false;

                function inject(key, src, attributes) {
                    if (injected[key]) return;
                    injected[key] = true;

                    var s = document.createElement('script');
                    s.defer = true;
                    if (nonce) s.nonce = nonce;
                    s.setAttribute('data-site', site);
                    s.setAttribute('data-base', base);
                    Object.keys(attributes).forEach(function (name) {
                        s.setAttribute(name, attributes[name]);
                    });
                    s.src = src;
                    document.head.appendChild(s);
                }

                function load() {
                    var attributes = {};
                    @if ($fulmoPerf !== null)
                    attributes['data-perf'] = perf;
                    @endif
                    inject('track', scriptUrl, attributes);
                    loaded = true;
                }

                function record() {
                    Object.keys(recordings).forEach(function (key) {
                        inject(key, recordings[key], {});
                    });
                }

                function forget() {
                    try {
                        localStorage.removeItem('fulmo_sid');
                        localStorage.removeItem('fulmo_cfg_cache_v1');
                    } catch (e) {}
                }

                function apply(detail) {
                    var choices = (detail && detail.choices) || {};
                    var a = choices.a === true;

                    if (a) {
                        if (!loaded) {
                            load();
                        } else if (!granted && window.fulmoTrackerConsent) {
                            window.fulmoTrackerConsent.set();
                        }
                        granted = true;

                        if (choices.rec === true) {
                            record();
                        }

                        return;
                    }

                    if (loaded && granted && window.fulmoTrackerConsent) {
                        window.fulmoTrackerConsent.set();
                    }
                    granted = false;
                    forget();
                }

                document.addEventListener('DOMContentLoaded', function () {
                    if (window.FulmoConsent && typeof window.FulmoConsent.onConsent === 'function') {
                        window.FulmoConsent.onConsent(apply);
                    }
                });
            })();
        </script>
    @endif
@endif
