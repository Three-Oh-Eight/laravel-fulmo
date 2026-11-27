<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Consent;

/**
 * The regional consent regime a visitor falls under, ported rule for rule from
 * fulmo-edge `src/consent.rs` (`resolve_strategy`, `strategy_config`,
 * `resolve_region`, `compute_consent_tier`), so the consent config answers
 * exactly what the Fulmo worker would for the same geo. The shared tier table
 * fixture from fulmo-edge is the specification.
 *
 * Failing closed: a country is only known when it is on the ISO 3166-1
 * alpha-2 allowlist; `T1`, `XX`, `EU`, `A1` and everything else count as
 * unknown, resolve to StrictOptin and report the `EU` region, so missing geo
 * never shows less of a wall than known geo would. This is the one place
 * that decides whether a country code is known.
 */
enum ConsentStrategy: string
{
    case StrictOptin = 'strict_optin';
    case EuStandard = 'eu_standard';
    case UsOptout = 'us_optout';
    case NoticeOnly = 'notice_only';
    // Advertises itself as notice_only on the wire, as the worker does.
    case Default = 'default';

    /** Every officially assigned ISO 3166-1 alpha-2 code (user-assigned and reserved codes are absent on purpose). */
    public const array ISO_3166_ALPHA2 = [
        'AD', 'AE', 'AF', 'AG', 'AI', 'AL', 'AM', 'AO', 'AQ', 'AR', 'AS', 'AT', 'AU', 'AW', 'AX', 'AZ',
        'BA', 'BB', 'BD', 'BE', 'BF', 'BG', 'BH', 'BI', 'BJ', 'BL', 'BM', 'BN', 'BO', 'BQ', 'BR', 'BS',
        'BT', 'BV', 'BW', 'BY', 'BZ', 'CA', 'CC', 'CD', 'CF', 'CG', 'CH', 'CI', 'CK', 'CL', 'CM', 'CN',
        'CO', 'CR', 'CU', 'CV', 'CW', 'CX', 'CY', 'CZ', 'DE', 'DJ', 'DK', 'DM', 'DO', 'DZ', 'EC', 'EE',
        'EG', 'EH', 'ER', 'ES', 'ET', 'FI', 'FJ', 'FK', 'FM', 'FO', 'FR', 'GA', 'GB', 'GD', 'GE', 'GF',
        'GG', 'GH', 'GI', 'GL', 'GM', 'GN', 'GP', 'GQ', 'GR', 'GS', 'GT', 'GU', 'GW', 'GY', 'HK', 'HM',
        'HN', 'HR', 'HT', 'HU', 'ID', 'IE', 'IL', 'IM', 'IN', 'IO', 'IQ', 'IR', 'IS', 'IT', 'JE', 'JM',
        'JO', 'JP', 'KE', 'KG', 'KH', 'KI', 'KM', 'KN', 'KP', 'KR', 'KW', 'KY', 'KZ', 'LA', 'LB', 'LC',
        'LI', 'LK', 'LR', 'LS', 'LT', 'LU', 'LV', 'LY', 'MA', 'MC', 'MD', 'ME', 'MF', 'MG', 'MH', 'MK',
        'ML', 'MM', 'MN', 'MO', 'MP', 'MQ', 'MR', 'MS', 'MT', 'MU', 'MV', 'MW', 'MX', 'MY', 'MZ', 'NA',
        'NC', 'NE', 'NF', 'NG', 'NI', 'NL', 'NO', 'NP', 'NR', 'NU', 'NZ', 'OM', 'PA', 'PE', 'PF', 'PG',
        'PH', 'PK', 'PL', 'PM', 'PN', 'PR', 'PS', 'PT', 'PW', 'PY', 'QA', 'RE', 'RO', 'RS', 'RU', 'RW',
        'SA', 'SB', 'SC', 'SD', 'SE', 'SG', 'SH', 'SI', 'SJ', 'SK', 'SL', 'SM', 'SN', 'SO', 'SR', 'SS',
        'ST', 'SV', 'SX', 'SY', 'SZ', 'TC', 'TD', 'TF', 'TG', 'TH', 'TJ', 'TK', 'TL', 'TM', 'TN', 'TO',
        'TR', 'TT', 'TV', 'TW', 'TZ', 'UA', 'UG', 'UM', 'US', 'UY', 'UZ', 'VA', 'VC', 'VE', 'VG', 'VI',
        'VN', 'VU', 'WF', 'WS', 'YE', 'YT', 'ZA', 'ZM', 'ZW',
    ];

    /** Explicit opt-in before anything. */
    public const array STRICT_OPTIN_COUNTRIES = ['DE', 'AT', 'BE', 'GB', 'KR'];

    /** GDPR-style opt-in. */
    public const array EU_COUNTRIES = [
        'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'HU', 'IE', 'IT', 'LV',
        'LT', 'LU', 'MT', 'NL', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE', 'CH', 'BR', 'GB', 'IS', 'LI',
        'NO',
    ];

    /** US states with opt-out privacy statutes. */
    public const array US_OPTOUT_STATES = ['CA', 'VA', 'CO', 'CT', 'UT', 'TX', 'OR', 'MT'];

    /** A privacy notice is enough. */
    public const array NOTICE_ONLY_COUNTRIES = ['AU', 'NZ', 'JP'];

    /** Countries reported as the `EU` region (the EU list plus KR). */
    public const array EU_REGION_COUNTRIES = [...self::EU_COUNTRIES, 'KR'];

    /**
     * The uppercase country code when it names a real country, else null.
     * Trimmed and case-folded, as the worker does.
     */
    public static function knownCountry(?string $country): ?string
    {
        if ($country === null) {
            return null;
        }

        $upper = strtoupper(trim($country));

        return in_array($upper, self::ISO_3166_ALPHA2, true) ? $upper : null;
    }

    /** The coarse region label: `EU` (also for unknown geo), `US` or `OTHER`. */
    public static function region(?string $country): string
    {
        $known = self::knownCountry($country);

        return match (true) {
            $known === null, in_array($known, self::EU_REGION_COUNTRIES, true) => 'EU',
            $known === 'US' => 'US',
            default => 'OTHER',
        };
    }

    /** The regime for a country and subdivision, first match wins. */
    public static function resolve(?string $country, ?string $region): self
    {
        $known = self::knownCountry($country);

        if ($known === null || in_array($known, self::STRICT_OPTIN_COUNTRIES, true)) {
            return self::StrictOptin;
        }

        if (in_array($known, self::EU_COUNTRIES, true)) {
            return self::EuStandard;
        }

        // No state means it may be an opt-out state, so opt-out rules apply.
        if ($known === 'US' && ($region === null || $region === '' || in_array(strtoupper($region), self::US_OPTOUT_STATES, true))) {
            return self::UsOptout;
        }

        if (in_array($known, self::NOTICE_ONLY_COUNTRIES, true)) {
            return self::NoticeOnly;
        }

        return self::Default;
    }

    /**
     * The tier the worker resolves (0 to 2): the stored choice, else the
     * strategy default; GPC caps every US visitor at 1; DNT never changes it.
     */
    public static function tier(?string $country, ?string $region, bool $gpc, ?string $cookie): int
    {
        $tier = ConsentCookie::tier($cookie) ?? self::resolve($country, $region)->defaultTier();

        if ($gpc && self::knownCountry($country) === 'US') {
            $tier = min($tier, 1);
        }

        return max(0, min(2, $tier));
    }

    /** The tier before any choice. */
    public function defaultTier(): int
    {
        return match ($this) {
            self::StrictOptin, self::EuStandard => 0,
            self::UsOptout, self::NoticeOnly, self::Default => 1,
        };
    }

    /** The machine name the consent config advertises. */
    public function wireName(): string
    {
        return $this === self::Default ? self::NoticeOnly->value : $this->value;
    }

    /**
     * The banner fields the consent config advertises for this strategy.
     *
     * @return array{showBanner: bool, bannerType: string, tier0Allowed: bool, requiresExplicitConsent: bool, supportsGpc: bool}
     */
    public function bannerConfig(): array
    {
        return match ($this) {
            self::StrictOptin => ['showBanner' => true, 'bannerType' => 'optin_strict', 'tier0Allowed' => false, 'requiresExplicitConsent' => true, 'supportsGpc' => false],
            self::EuStandard => ['showBanner' => true, 'bannerType' => 'optin', 'tier0Allowed' => true, 'requiresExplicitConsent' => false, 'supportsGpc' => false],
            self::UsOptout => ['showBanner' => true, 'bannerType' => 'optout', 'tier0Allowed' => true, 'requiresExplicitConsent' => false, 'supportsGpc' => true],
            self::NoticeOnly, self::Default => ['showBanner' => false, 'bannerType' => 'none', 'tier0Allowed' => true, 'requiresExplicitConsent' => false, 'supportsGpc' => false],
        };
    }
}
