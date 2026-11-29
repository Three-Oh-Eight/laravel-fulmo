{{--
    <x-fulmo::tracker />: the Fulmo consent banner and the consent-gated
    analytics tracker, for the <head> of every visitor layout.

    The banner bundle is published to public/vendor/fulmo (VERSION records the
    build) and boots itself from the consent config route, whose answer follows
    the visitor's geo (ConsentStrategy). The bundle renders while the consent
    side is on (consent.enabled), whether the tracker is on or not; the loader
    only while the tracker is (enabled, plus a site), and it
    waits for the bundle, so without the bundle it never injects track.js.
    track.js keeps a session id in localStorage (fulmo_sid) and sends a load
    beacon, so it is never a plain <script src> tag: this inline loader
    injects it once the bundle reports the Analytics (`a`) category on, with
    data-base pointing at this origin so its config and beacons stay
    first-party, and with this script's nonce.

    The bundle reports a choice through FulmoConsent.onConsent on every page:
    the stored one, else its strategy default (`a` on for bannerType optout and
    none, off for optin and optin_strict). A rejection stops the tracker: it
    re-reads the consent cookie (fulmoTrackerConsent.set) and its storage keys
    go. Both script tags carry the nonce from fulmo-forwarder.csp_nonce.

    With performance.enabled on, the injected tag also carries data-perf
    (GET {prefix}/perf.js); without it, no attribute and no performance code.
    track.js loads the module only when FulmoConsent.grantedAtLoad() is true,
    so a grant made on this page starts measuring on the next page view.

    For each recording feature that is on (heatmap, forms, replay: the
    tracker plus its enabled switch) one inert tag is rendered:
    <script type="text/plain" data-consent="a rec" src=GET {prefix}/heatmap.js|forms.js|replay.js>.
    The banner's activateGated() turns it into a live script only while the
    visitor has granted Analytics and Recordings. No loader code here;
    nothing is rendered for a feature that is off.

    Every shipped file is referenced with ?v= and its content version
    (Fulmo::consentScriptUrl(), Fulmo::performanceScriptUrl(),
    Fulmo::trackerScriptUrl()), so a new release is fetched at once despite
    long static-file caching. track.js is the bundled copy at GET
    {prefix}/track.js unless script_url names an external one; then its ?v=
    is the version Fulmo publishes at {script_url}.version (ScriptVersion),
    read from the app cache and refreshed after the response, never inline.
--}}
@php($fulmo = app(\ThreeOhEight\Fulmo\Fulmo::class))
@if ($fulmo->consentEnabled() || $fulmo->trackerEnabled())
    @php($fulmoNonce = $fulmo->cspNonce())
    @if ($fulmo->consentEnabled())
        <script src="{{ $fulmo->consentScriptUrl() }}" defer data-site="{{ $fulmo->site() }}" data-base="{{ $fulmo->consentBase() }}" data-auto @if ($fulmoNonce) nonce="{{ $fulmoNonce }}" @endif></script>
    @endif
    @foreach (\ThreeOhEight\Fulmo\Recording\Recording::cases() as $fulmoRecording)
        @if ($fulmo->recordingEnabled($fulmoRecording))
            <script type="text/plain" data-consent="a rec" src="{{ $fulmo->recordingScriptUrl($fulmoRecording) }}" data-base="{{ $fulmo->trackerBase() }}" data-site="{{ $fulmo->site() }}" @if ($fulmoNonce) nonce="{{ $fulmoNonce }}" @endif></script>
        @endif
    @endforeach
    @if ($fulmo->trackerEnabled())
        <script data-fulmo-tracker @if ($fulmoNonce) nonce="{{ $fulmoNonce }}" @endif>
            (function () {
                var scriptUrl = @js($fulmo->trackerScriptUrl());
                var site = @js($fulmo->site());
                var base = @js($fulmo->trackerBase());
                @if ($fulmo->performanceScriptUrl() !== null)
                var perf = @js($fulmo->performanceScriptUrl());
                @endif
                var nonce = document.currentScript ? document.currentScript.nonce : '';
                var loaded = false;
                var granted = false;

                function load() {
                    var s = document.createElement('script');
                    s.defer = true;
                    if (nonce) s.nonce = nonce;
                    s.setAttribute('data-site', site);
                    s.setAttribute('data-base', base);
                    @if ($fulmo->performanceScriptUrl() !== null)
                    s.setAttribute('data-perf', perf);
                    @endif
                    s.src = scriptUrl;
                    document.head.appendChild(s);
                    loaded = true;
                }

                function forget() {
                    try {
                        localStorage.removeItem('fulmo_sid');
                        localStorage.removeItem('fulmo_cfg_cache_v1');
                    } catch (e) {}
                }

                function apply(detail) {
                    var a = !!(detail && detail.choices && detail.choices.a === true);

                    if (a) {
                        if (!loaded) {
                            load();
                        } else if (!granted && window.fulmoTrackerConsent) {
                            window.fulmoTrackerConsent.set();
                        }
                        granted = true;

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
