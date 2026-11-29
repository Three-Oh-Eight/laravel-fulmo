<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Consent;

use Closure;
use Illuminate\Http\Request;

/**
 * Per-request memoisation on `$request->attributes` (keys namespaced
 * `fulmo.*`). The value lives on the request object itself, so a different
 * request (tests reuse the application) never sees it, and each slot also
 * carries a fingerprint of the inputs it was computed from, so a changed
 * input (a config value, the geo) recomputes instead of returning a stale
 * value. Without a bound request (console) nothing is memoised.
 */
final class RequestMemo
{
    /**
     * @template T
     *
     * @param  Closure(): T  $compute
     * @return T
     */
    public static function remember(string $key, string $fingerprint, Closure $compute, ?Request $request = null): mixed
    {
        $request ??= self::current();

        if ($request === null) {
            return $compute();
        }

        $slot = $request->attributes->get($key);

        if (is_array($slot) && ($slot['fp'] ?? null) === $fingerprint) {
            return $slot['value'];
        }

        $value = $compute();
        $request->attributes->set($key, ['fp' => $fingerprint, 'value' => $value]);

        return $value;
    }

    private static function current(): ?Request
    {
        if (! app()->bound('request')) {
            return null;
        }

        $request = app('request');

        return $request instanceof Request ? $request : null;
    }
}
