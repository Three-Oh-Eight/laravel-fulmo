<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Consent;

use Illuminate\Http\Request;

/**
 * The rate-limit key for the consent endpoints: an HMAC (keyed with the app
 * key) of the visitor's address, where an IPv6 address counts by its /64
 * prefix and an IPv4 address in full. One host is routinely handed a whole
 * /64, so keying on the full IPv6 address would give it 2^64 budgets. The
 * HMAC keeps the address out of the cache in any form a dictionary of the
 * IPv4 space could reverse.
 */
final class ConsentRateKey
{
    public static function for(string $limiter, Request $request): string
    {
        return $limiter.':'.hash_hmac('sha256', self::network((string) $request->ip()), (string) config('app.key'));
    }

    /** The address an IPv4 visitor has, the /64 an IPv6 visitor sits in. */
    public static function network(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return $ip;
        }

        if (preg_match('/^::ffff:(\d{1,3}(?:\.\d{1,3}){3})$/i', $ip, $mapped) === 1) {
            return $mapped[1];
        }

        $packed = (string) inet_pton($ip);

        return bin2hex(substr($packed, 0, 8)).'::/64';
    }
}
