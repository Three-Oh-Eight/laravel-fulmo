{{--
    <x-fulmo::tracker />: the Fulmo consent banner and the consent-gated
    analytics tracker, for the <head> of every visitor layout.

    The banner bundle is published to public/vendor/fulmo (VERSION records the
    build) and boots itself from the consent config route, whose answer follows
    the visitor's geo (ConsentStrategy). Nothing renders while the forwarder is
    off. track.js keeps a session id in localStorage (fulmo_sid) and sends a
    load beacon, so it is never a plain <script src> tag: this inline loader
    injects it once the bundle reports the Analytics (`a`) category on, with
    data-base pointing at this origin so its config and beacons stay
    first-party, and with this script's nonce.

    The bundle reports a choice through FulmoConsent.onConsent on every page:
    the stored one, else its strategy default (`a` on for bannerType optout and
    none, off for optin and optin_strict). A rejection stops the tracker: it
    re-reads the consent cookie (fulmoTrackerConsent.set) and its storage keys
    go. Both script tags carry the nonce from fulmo-forwarder.csp_nonce.
--}}
@php($fulmo = app(\ThreeOhEight\Fulmo\Fulmo::class))
@if ($fulmo->enabled())
    @php($fulmoNonce = $fulmo->cspNonce())
    <script src="/vendor/fulmo/fulmo-consent.min.js" defer data-site="{{ $fulmo->site() }}" data-base="{{ $fulmo->consentBase() }}" data-auto @if ($fulmoNonce) nonce="{{ $fulmoNonce }}" @endif></script>
    @if ($fulmo->trackerEnabled())
        <script data-fulmo-tracker @if ($fulmoNonce) nonce="{{ $fulmoNonce }}" @endif>
            (function () {
                var scriptUrl = @js($fulmo->scriptUrl());
                var site = @js($fulmo->site());
                var base = @js($fulmo->trackerBase());
                var nonce = document.currentScript ? document.currentScript.nonce : '';
                var loaded = false;
                var granted = false;

                function load() {
                    var s = document.createElement('script');
                    s.defer = true;
                    if (nonce) s.nonce = nonce;
                    s.setAttribute('data-site', site);
                    s.setAttribute('data-base', base);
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
