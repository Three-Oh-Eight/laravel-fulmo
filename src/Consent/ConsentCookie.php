<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Consent;

/**
 * Reads the `fulmo_consent` cookie the Fulmo banner writes, the way
 * fulmo-edge's `parse_consent_cookie` does, so the tier this app applies to a
 * beacon matches Fulmo's.
 *
 * Forms: the granular `v=3&a=1&sd=1&om=1&dl=1&utm=1&mk=1` (`v` is the policy
 * version, never the tier: `a=0` is tier 0, `a=1` with `utm=1` tier 2, `a=1`
 * otherwise tier 1), the words `full` / `basic` / `none`, and a legacy bare
 * integer read with JavaScript's lenient parseInt. Possibly URL-encoded.
 *
 * The cookie is written by script, so the application must exclude it from
 * cookie encryption; EncryptCookies would otherwise drop it as unreadable.
 */
final class ConsentCookie
{
    public const string NAME = 'fulmo_consent';

    /** The tier the cookie states, or null when there is no readable choice. */
    public static function tier(?string $raw): ?int
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        $value = trim(rawurldecode($raw));

        $word = match ($value) {
            'full' => 2,
            'basic' => 1,
            'none' => 0,
            default => null,
        };

        if ($word !== null) {
            return $word;
        }

        if (str_contains($value, '=')) {
            if (self::flag($value, 'a') !== 1) {
                return 0;
            }

            return self::flag($value, 'utm') === 1 ? 2 : 1;
        }

        return self::parseInt($value);
    }

    /**
     * The choices the cookie states per category, or null when there is no
     * readable choice (the same cookies tier() reads).
     *
     * `v` is the policy version, null when the cookie names none. A category
     * is true when its flag reads as 1 the way tier() reads `a` and `utm`
     * (and fulmo-edge does): JavaScript parseInt, so `01` and `1x` count as
     * 1, and of a duplicated key the first pair wins.
     *
     * `mk` is null only for a granular cookie that predates it and grants
     * `a`, where the strategy default applies (per the host contract). It
     * is never granted by default after a rejection: a pre-`mk` cookie with
     * `a` off, and the word and bare integer forms (which carry only a tier,
     * granting `a` from tier 1 and `utm` at tier 2), leave `mk` false.
     *
     * `rec` (recordings) is only ever true when the granular cookie states
     * `rec=1`: absent means false, and the word and bare integer forms
     * (`full` included) never grant it.
     *
     * @return array{v: ?int, a: bool, sd: bool, om: bool, dl: bool, utm: bool, mk: ?bool, rec: bool}|null
     */
    public static function flags(?string $raw): ?array
    {
        $tier = self::tier($raw);

        if ($tier === null) {
            return null;
        }

        $value = trim(rawurldecode((string) $raw));

        if (! str_contains($value, '=')) {
            return ['v' => null, 'a' => $tier >= 1, 'sd' => false, 'om' => false, 'dl' => false, 'utm' => $tier >= 2, 'mk' => false, 'rec' => false];
        }

        $a = self::flag($value, 'a') === 1;
        $mk = self::rawFlag($value, 'mk');

        return [
            'v' => ($v = self::rawFlag($value, 'v')) !== null ? self::parseInt($v) : null,
            'a' => $a,
            'sd' => self::flag($value, 'sd') === 1,
            'om' => self::flag($value, 'om') === 1,
            'dl' => self::flag($value, 'dl') === 1,
            'utm' => self::flag($value, 'utm') === 1,
            'mk' => $mk !== null ? self::parseInt($mk) === 1 : ($a ? null : false),
            'rec' => self::flag($value, 'rec') === 1,
        ];
    }

    /** One `key=value` flag of the granular form, 0 when absent or unreadable. */
    private static function flag(string $cookie, string $key): int
    {
        $flag = self::rawFlag($cookie, $key);

        return $flag !== null ? self::parseInt($flag) ?? 0 : 0;
    }

    /** The trimmed raw value of one `key=value` pair, null when absent. */
    private static function rawFlag(string $cookie, string $key): ?string
    {
        foreach (explode('&', $cookie) as $pair) {
            if (! str_contains($pair, '=')) {
                continue;
            }

            [$name, $flag] = explode('=', $pair, 2);

            if (trim($name) === $key) {
                return trim($flag);
            }
        }

        return null;
    }

    /** JavaScript's parseInt(value, 10): leading sign and digits, null for NaN. */
    private static function parseInt(string $input): ?int
    {
        return preg_match('/^\s*([+-]?)(\d+)/', $input, $match) === 1
            ? (int) ($match[1].$match[2])
            : null;
    }
}
