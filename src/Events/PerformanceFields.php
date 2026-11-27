<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Events;

/**
 * The whitelist for a `type: "perf"` beacon: the page speed fields a tier 1
 * or higher visitor's browser may send, each checked on its own. A field that
 * is missing, of the wrong type, out of range or not in its fixed list is
 * dropped, never clamped (a clamped value would distort the percentiles). A
 * part (`ttfb_*`, `lcp_*` timing parts, `inp_*` timing parts) is dropped when
 * its metric is absent or when it is larger than its metric. Without any
 * metric (`ttfb`, `fcp`, `lcp`, `inp`, `cls`) the whole event is dropped.
 *
 * Nothing that identifies the visitor or the browser is ever kept: no session
 * or tracker id, no address, no user agent, no visitor hash. Selectors are the
 * ones the browser's safeSelector() builds (tag, an id and classes of lower
 * case letters and dashes, ` > ` combinators); anything else is dropped, and
 * so is a selector with a token that may name a person (SELECTOR_DENY_TOKEN).
 * A script entry's `path` is kept only for a first party script file that is
 * not the page itself (LOAF_PATH_PATTERN); otherwise only `path` is dropped.
 *
 * validate() is pure: it reads only the payload (including the envelope
 * `path`, the page path, for the script path rule), so Fulmo can run the same
 * fixture (tests/fixtures/perf_payload_cases.json) against its own validator.
 */
final class PerformanceFields
{
    /** Integer milliseconds, inclusive. */
    public const int MAX_MS = 60_000;

    public const float MAX_CLS = 10.0;

    public const int MIN_STATUS = 100;

    public const int MAX_STATUS = 599;

    /** Transfer size in bytes, inclusive (2^31 - 1, an Elasticsearch integer). */
    public const int MAX_TRANSFER_SIZE = 2_147_483_647;

    public const int MAX_SELECTOR_LENGTH = 120;

    public const int MAX_LOAF_ENTRIES = 3;

    public const int MAX_LOAF_PATH_LENGTH = 160;

    public const int MAX_LOAF_FUNCTION_LENGTH = 64;

    /** The integer metrics; at least one of these or `cls` must survive. */
    public const array METRICS = ['ttfb', 'fcp', 'lcp', 'inp'];

    /** Each part and the metric it may not exceed. */
    public const array PARTS = [
        'ttfb_wait' => 'ttfb',
        'ttfb_cache' => 'ttfb',
        'ttfb_dns' => 'ttfb',
        'ttfb_conn' => 'ttfb',
        'ttfb_req' => 'ttfb',
        'lcp_ttfb' => 'lcp',
        'lcp_delay' => 'lcp',
        'lcp_load' => 'lcp',
        'lcp_render' => 'lcp',
        'inp_input' => 'inp',
        'inp_proc' => 'inp',
        'inp_pres' => 'inp',
    ];

    public const array VERSIONS = [1];

    public const array NAV_TYPES = ['navigate', 'reload', 'back_forward', 'bfcache', 'prerender', 'restore'];

    public const array PAGEVIEW_TYPES = ['first', 'next', 'return'];

    public const array EFFECTIVE_CONNECTION_TYPES = ['slow-2g', '2g', '3g', '4g'];

    public const array DEVICE_MEMORY = [0.25, 0.5, 1.0, 2.0, 4.0, 8.0];

    public const array VIEWPORTS = ['xs', 'sm', 'md', 'lg', 'xl'];

    public const array LCP_TYPES = ['image', 'text', 'video', 'bg'];

    public const array LCP_PRIORITIES = ['high', 'low', 'auto'];

    /** File extensions of an LCP resource, lower case. */
    public const array LCP_FILE_TYPES = ['avif', 'webp', 'jpg', 'jpeg', 'png', 'gif', 'svg', 'jxl', 'bmp', 'ico', 'mp4', 'webm', 'ogv', 'mov'];

    /** Event types of an INP interaction (pointer, mouse, touch, keyboard, input). */
    public const array INP_EVENT_TYPES = [
        'pointerdown', 'pointerup', 'pointercancel',
        'mousedown', 'mouseup', 'click', 'dblclick', 'auxclick', 'contextmenu',
        'touchstart', 'touchend', 'touchcancel',
        'keydown', 'keyup', 'keypress',
        'beforeinput', 'input', 'compositionstart', 'compositionupdate', 'compositionend',
    ];

    /** PerformanceScriptTiming.invokerType values (Long Animation Frames API). */
    public const array LOAF_INVOKER_TYPES = ['user-callback', 'event-listener', 'resolve-promise', 'reject-promise', 'classic-script', 'module-script'];

    public const string TEMPLATE_PATTERN = '/^[a-z0-9][a-z0-9_.\/-]{0,63}$/D';

    public const string CLIENT_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9 ._-]{0,31}$/D';

    public const string PROTOCOL_PATTERN = '/^[a-z0-9][a-z0-9.\/-]{0,15}$/D';

    public const string HOST_PATTERN = '/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/D';

    /**
     * What safeSelector() can build: up to five compounds (the element and at
     * most four ancestors) joined by ` > `; each a lower case tag, an optional
     * `#id` and up to three `.class`, both `[a-z][a-z-]{1,30}`. Length is
     * checked separately (MAX_SELECTOR_LENGTH).
     */
    public const string SELECTOR_PATTERN = '/^[a-z][a-z0-9-]{0,31}(?:#[a-z][a-z-]{1,30})?(?:\.[a-z][a-z-]{1,30}){0,3}(?: > [a-z][a-z0-9-]{0,31}(?:#[a-z][a-z-]{1,30})?(?:\.[a-z][a-z-]{1,30}){0,3}){0,4}$/D';

    /**
     * A selector's `#id` and `.class` tokens that may name a person (for
     * example `comment-author-jansen`, `user-pietje`): a deny word as a whole
     * dash-separated part of the token. `username-field` is one part
     * (`username`), so it is not matched. Any match drops the whole selector.
     */
    public const string SELECTOR_DENY_TOKEN = '/(^|-)(author|user|byuser|member|profile|customer|account|name)(-|$)/D';

    /**
     * A script file path: up to six directory segments and a file name of
     * `[A-Za-z0-9._-]` (40 and 64 characters at most) ending in `.js` or
     * `.mjs`, and no longer than MAX_LOAF_PATH_LENGTH. Digits are allowed, so
     * a hashed or versioned segment (`/assets/12345/app.js`) is kept. Kept
     * only for a first party entry and only when it differs from the page
     * path (an inline script reports the document URL as its source).
     */
    public const string LOAF_PATH_PATTERN = '/^\/(?:[A-Za-z0-9._-]{1,40}\/){0,6}[A-Za-z0-9._-]{1,64}\.m?js$/D';

    public const string LOAF_FUNCTION_PATTERN = '/^[A-Za-z0-9_$.<>]{1,64}$/D';

    /**
     * The validated performance fields, in a fixed order, or null when no
     * metric survives. Envelope keys (`type`, `ts`, `path`, `s`) are not part
     * of the result.
     *
     * @param  array<array-key, mixed>  $payload
     * @return array<string, mixed>|null
     */
    public static function validate(array $payload): ?array
    {
        $fields = [
            'v' => self::oneOf($payload['v'] ?? null, self::VERSIONS),
            'tpl' => self::matching($payload['tpl'] ?? null, self::TEMPLATE_PATTERN),
            'browser' => self::matching($payload['browser'] ?? null, self::CLIENT_PATTERN),
            'os' => self::matching($payload['os'] ?? null, self::CLIENT_PATTERN),
            'device' => self::matching($payload['device'] ?? null, self::CLIENT_PATTERN),
            'nav' => self::oneOf($payload['nav'] ?? null, self::NAV_TYPES),
            'pvt' => self::oneOf($payload['pvt'] ?? null, self::PAGEVIEW_TYPES),
            'proto' => self::matching($payload['proto'] ?? null, self::PROTOCOL_PATTERN),
            'st' => self::integer($payload['st'] ?? null, self::MIN_STATUS, self::MAX_STATUS),
            'tsz' => self::integer($payload['tsz'] ?? null, 0, self::MAX_TRANSFER_SIZE),
            'ect' => self::oneOf($payload['ect'] ?? null, self::EFFECTIVE_CONNECTION_TYPES),
            'mem' => self::memory($payload['mem'] ?? null),
            'vw' => self::oneOf($payload['vw'] ?? null, self::VIEWPORTS),
        ];

        foreach (self::METRICS as $metric) {
            $fields[$metric] = self::integer($payload[$metric] ?? null, 0, self::MAX_MS);
        }

        $fields['cls'] = self::cls($payload['cls'] ?? null);

        if (array_filter([...self::METRICS, 'cls'], fn (string $metric): bool => $fields[$metric] !== null) === []) {
            return null;
        }

        foreach (self::PARTS as $part => $metric) {
            $value = self::integer($payload[$part] ?? null, 0, self::MAX_MS);
            $fields[$part] = $value !== null && $fields[$metric] !== null && $value <= $fields[$metric] ? $value : null;
        }

        $fields += [
            'lcp_el' => self::selector($payload['lcp_el'] ?? null),
            'lcp_type' => self::oneOf($payload['lcp_type'] ?? null, self::LCP_TYPES),
            'lcp_ft' => self::oneOf($payload['lcp_ft'] ?? null, self::LCP_FILE_TYPES),
            'lcp_lazy' => is_bool($payload['lcp_lazy'] ?? null) ? $payload['lcp_lazy'] : null,
            'lcp_prio' => self::oneOf($payload['lcp_prio'] ?? null, self::LCP_PRIORITIES),
            'lcp_host' => self::matching($payload['lcp_host'] ?? null, self::HOST_PATTERN),
            'inp_el' => self::selector($payload['inp_el'] ?? null),
            'inp_evt' => self::oneOf($payload['inp_evt'] ?? null, self::INP_EVENT_TYPES),
            'cls_el' => self::selector($payload['cls_el'] ?? null),
            'loaf' => self::loaf($payload['loaf'] ?? null, $payload['path'] ?? null),
        ];

        return array_filter($fields, fn (mixed $value): bool => $value !== null);
    }

    /**
     * At most three script entries; more is an invalid field (dropped, not
     * cut). An entry with an invalid sub-field is dropped; `dur` is required,
     * the other sub-fields are optional. `path` is the exception: an invalid
     * one, one of a script that is not first party, or the page path itself
     * drops `path` only and the entry stays.
     *
     * @return list<array<string, mixed>>|null
     */
    private static function loaf(mixed $value, mixed $pagePath): ?array
    {
        if (! is_array($value) || ! array_is_list($value) || $value === [] || count($value) > self::MAX_LOAF_ENTRIES) {
            return null;
        }

        $entries = [];

        foreach ($value as $entry) {
            if (($entry = self::loafEntry($entry, $pagePath)) !== null) {
                $entries[] = $entry;
            }
        }

        return $entries === [] ? null : $entries;
    }

    /** @return array<string, mixed>|null */
    private static function loafEntry(mixed $entry, mixed $pagePath): ?array
    {
        if (! is_array($entry) || array_is_list($entry)) {
            return null;
        }

        $path = ($entry['fp'] ?? null) === true ? self::loafPath($entry['path'] ?? null, $pagePath) : null;

        if ($path === null) {
            unset($entry['path']);
        } else {
            $entry['path'] = $path;
        }

        $checks = [
            'host' => fn (mixed $v): mixed => self::matching($v, self::HOST_PATTERN),
            'path' => fn (mixed $v): mixed => $v,
            'fn' => fn (mixed $v): mixed => self::matching($v, self::LOAF_FUNCTION_PATTERN),
            'inv' => fn (mixed $v): mixed => self::oneOf($v, self::LOAF_INVOKER_TYPES),
            'dur' => fn (mixed $v): mixed => self::integer($v, 0, self::MAX_MS),
            'fp' => fn (mixed $v): mixed => is_bool($v) ? $v : null,
        ];

        if (! array_key_exists('dur', $entry)) {
            return null;
        }

        $kept = [];

        foreach ($checks as $key => $check) {
            if (! array_key_exists($key, $entry)) {
                continue;
            }

            if (($checked = $check($entry[$key])) === null) {
                return null;
            }

            $kept[$key] = $checked;
        }

        return $kept;
    }

    /** A first party script path that matches LOAF_PATH_PATTERN, fits and is not the page path. */
    private static function loafPath(mixed $value, mixed $pagePath): ?string
    {
        if (! is_string($value) || strlen($value) > self::MAX_LOAF_PATH_LENGTH || $value === $pagePath) {
            return null;
        }

        return self::matching($value, self::LOAF_PATH_PATTERN);
    }

    private static function selector(mixed $value): ?string
    {
        if (! is_string($value) || strlen($value) > self::MAX_SELECTOR_LENGTH || self::matching($value, self::SELECTOR_PATTERN) === null) {
            return null;
        }

        preg_match_all('/[#.]([a-z][a-z-]*)/', $value, $tokens);

        foreach ($tokens[1] as $token) {
            if (preg_match(self::SELECTOR_DENY_TOKEN, $token) === 1) {
                return null;
            }
        }

        return $value;
    }

    private static function matching(mixed $value, string $pattern): ?string
    {
        return is_string($value) && preg_match($pattern, $value) === 1 ? $value : null;
    }

    /** @param  array<int, string|int>  $allowed */
    private static function oneOf(mixed $value, array $allowed): string|int|null
    {
        return (is_string($value) || is_int($value)) && in_array($value, $allowed, true) ? $value : null;
    }

    /** A whole number in range; a float is accepted only when it has no fraction. */
    private static function integer(mixed $value, int $min, int $max): ?int
    {
        if (is_float($value) && is_finite($value) && floor($value) === $value && abs($value) <= PHP_INT_MAX) {
            $value = (int) $value;
        }

        return is_int($value) && $value >= $min && $value <= $max ? $value : null;
    }

    private static function memory(mixed $value): ?float
    {
        if (! is_int($value) && ! is_float($value)) {
            return null;
        }

        return in_array((float) $value, self::DEVICE_MEMORY, true) ? (float) $value : null;
    }

    /** 0 to 10, rounded to four decimals. */
    private static function cls(mixed $value): ?float
    {
        if (! is_int($value) && ! (is_float($value) && is_finite($value))) {
            return null;
        }

        return $value >= 0 && $value <= self::MAX_CLS ? round((float) $value, 4) : null;
    }
}
