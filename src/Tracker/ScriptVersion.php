<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Tracker;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Http\Client\Response;

use function Illuminate\Support\defer;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * The content version of an external track.js (script_url set), learned
 * over HTTP. The bundled copy (script_url unset) never comes here: it is
 * versioned by its content hash (Fulmo::trackerScriptUrl()).
 *
 * An external track.js lives on Fulmo, which serves it with a one year
 * max-age behind a CDN, so the loader must carry a version that
 * changes with its content. Fulmo publishes it next to the script, at
 * {script_url}.version (or fulmo-forwarder.script_version.url), as
 * {"version":"<content hash>"} with a short max-age.
 *
 * Rendering never waits for Fulmo. current() only reads the app cache: a
 * fresh entry (script_version.ttl seconds) answers directly; without one it
 * answers the last known version (a forever entry, or null) and defers a
 * refresh until after the response. The refresh takes a cache lock, so of
 * many processes that find the entry stale at once only one asks Fulmo, with
 * a TIMEOUT_SECONDS timeout. A 404 or 410 means Fulmo has no version source:
 * no version, for one ttl. Any other failure (timeout, 5xx, a body without a
 * valid version) keeps the last known version and retries after at most
 * RETRY_SECONDS. Nothing here throws.
 */
final class ScriptVersion
{
    public const string CACHE_PREFIX = 'fulmo-forwarder:script-version:';

    /** Appended to the script URL (without its query) when script_version.url is not set. */
    public const string SOURCE_SUFFIX = '.version';

    public const int TIMEOUT_SECONDS = 2;

    /** How soon a failed fetch is retried, capped by the ttl. */
    public const int RETRY_SECONDS = 60;

    public const int LOCK_SECONDS = 10;

    public const int DEFAULT_TTL = 600;

    /** A version is used in a URL: a short token of safe characters only. */
    public const string PATTERN = '/^[A-Za-z0-9._-]{1,64}$/';

    /** Whether versioning is switched on (fulmo-forwarder.script_version.enabled, default true). */
    public function enabled(): bool
    {
        return (bool) config('fulmo-forwarder.script_version.enabled', true);
    }

    /** Seconds a fetched version is trusted before it is checked again. */
    public function ttl(): int
    {
        return max(1, (int) config('fulmo-forwarder.script_version.ttl', self::DEFAULT_TTL));
    }

    /**
     * Where the version of $scriptUrl is published: script_version.url when
     * set, else the script URL without query and fragment plus SOURCE_SUFFIX.
     * Null for anything that is not an absolute http(s) URL.
     */
    public function sourceUrl(string $scriptUrl): ?string
    {
        $configured = trim((string) config('fulmo-forwarder.script_version.url', ''));
        $url = $configured !== '' ? $configured : self::derive($scriptUrl);

        return $url !== null && preg_match('#^https?://[^/?\#\s]+#i', $url) === 1 ? $url : null;
    }

    /**
     * The known version of $scriptUrl, from the cache only, or null. A stale
     * or missing entry schedules one refresh after the response.
     */
    public function current(string $scriptUrl): ?string
    {
        if (! $this->enabled()) {
            return null;
        }

        $source = $this->sourceUrl($scriptUrl);

        if ($source === null) {
            return null;
        }

        try {
            $fresh = Cache::get($this->freshKey($source));

            if (is_array($fresh) && array_key_exists('version', $fresh)) {
                return self::valid($fresh['version']);
            }

            defer(fn () => $this->refresh($source), self::CACHE_PREFIX.sha1($source), always: true);

            return self::valid(Cache::get($this->lastKey($source)));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Fetch the version from $source unless another process holds the lock
     * or has refreshed it meanwhile. Never throws.
     */
    public function refresh(string $source): void
    {
        try {
            $store = Cache::getStore();

            if (! $store instanceof LockProvider) {
                $this->refreshUnlocked($source);

                return;
            }

            $lock = $store->lock($this->freshKey($source).':lock', self::LOCK_SECONDS);

            if (! $lock->get()) {
                return;
            }

            try {
                $this->refreshUnlocked($source);
            } finally {
                $lock->release();
            }
        } catch (Throwable) {
            // A broken cache or lock store must not surface after the response either.
        }
    }

    private function refreshUnlocked(string $source): void
    {
        if (is_array(Cache::get($this->freshKey($source)))) {
            return;
        }

        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->connectTimeout(self::TIMEOUT_SECONDS)
                ->acceptJson()
                ->get($source);
        } catch (Throwable) {
            $this->keepLastKnown($source);

            return;
        }

        if (in_array($response->status(), [404, 410], true)) {
            Cache::put($this->freshKey($source), ['version' => null], $this->ttl());
            Cache::forget($this->lastKey($source));

            return;
        }

        $version = $response->successful() ? self::versionFrom($response) : null;

        if ($version === null) {
            $this->keepLastKnown($source);

            return;
        }

        Cache::put($this->freshKey($source), ['version' => $version], $this->ttl());
        Cache::forever($this->lastKey($source), $version);
    }

    /** Remember the last known version (or none) as fresh until the retry. */
    private function keepLastKnown(string $source): void
    {
        Cache::put(
            $this->freshKey($source),
            ['version' => self::valid(Cache::get($this->lastKey($source)))],
            min($this->ttl(), self::RETRY_SECONDS),
        );
    }

    private static function versionFrom(Response $response): ?string
    {
        try {
            $body = $response->json();
        } catch (Throwable) {
            return null;
        }

        return is_array($body) ? self::valid($body['version'] ?? null) : null;
    }

    private static function valid(mixed $version): ?string
    {
        return is_string($version) && preg_match(self::PATTERN, $version) === 1 ? $version : null;
    }

    private static function derive(string $scriptUrl): ?string
    {
        $url = trim($scriptUrl);
        $cut = strcspn($url, '?#');
        $url = substr($url, 0, $cut);

        return $url === '' ? null : $url.self::SOURCE_SUFFIX;
    }

    private function freshKey(string $source): string
    {
        return self::CACHE_PREFIX.sha1($source);
    }

    private function lastKey(string $source): string
    {
        return self::CACHE_PREFIX.sha1($source).':last';
    }
}
