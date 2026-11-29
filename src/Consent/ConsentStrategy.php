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
 *
 * On top of the regional rules, fulmo-forwarder.consent.minimum_strategy
 * sets a floor (resolve()): a controller established in the EU/EEA is bound
 * by its own cookie law for every visitor, wherever they are.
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

    /**
     * GDPR-style opt-in. Includes the EU outermost regions with their own
     * ISO code (GP, MQ, GF, RE, YT, MF: French law) and Åland (AX: Finnish
     * law), which are EU territory. BL and PM are not, so they stay out.
     */
    public const array EU_COUNTRIES = [
        'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'HU', 'IE', 'IT', 'LV',
        'LT', 'LU', 'MT', 'NL', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE', 'CH', 'BR', 'GB', 'IS', 'LI',
        'NO', 'GP', 'MQ', 'GF', 'RE', 'YT', 'MF', 'AX',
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

        return isset(self::set('iso')[$upper]) ? $upper : null;
    }

    /**
     * A constant list as a flipped-key lookup, built once per process (the
     * lists are constants, so this is safe across requests).
     *
     * @return array<string, int>
     */
    private static function set(string $name): array
    {
        static $sets = [];

        return $sets[$name] ??= array_flip(match ($name) {
            'iso' => self::ISO_3166_ALPHA2,
            'strict' => self::STRICT_OPTIN_COUNTRIES,
            'eu' => self::EU_COUNTRIES,
            'euRegion' => self::EU_REGION_COUNTRIES,
            'usStates' => self::US_OPTOUT_STATES,
            default => self::NOTICE_ONLY_COUNTRIES,
        });
    }

    /** The coarse region label: `EU` (also for unknown geo), `US` or `OTHER`. */
    public static function region(?string $country): string
    {
        $known = self::knownCountry($country);

        return match (true) {
            $known === null, isset(self::set('euRegion')[$known]) => 'EU',
            $known === 'US' => 'US',
            default => 'OTHER',
        };
    }

    /**
     * The effective regime for a visitor: the regional one (regional()), raised
     * to fulmo-forwarder.consent.minimum_strategy when that floor is stricter.
     * Every caller (the consent config, the flags, the tier, the beacons) goes
     * through here, so the floor cannot be bypassed.
     */
    public static function resolve(?string $country, ?string $region): self
    {
        $floor = self::minimum();

        // Memoised per request (`fulmo.strategy`), fingerprinted by its inputs.
        return RequestMemo::remember(
            'fulmo.strategy',
            ($country ?? "\0").'|'.($region ?? "\0").'|'.($floor === null ? "\0" : $floor->value),
            static function () use ($country, $region, $floor): self {
                $regional = self::regional($country, $region);

                return $floor === null ? $regional : $regional->atLeast($floor);
            },
        );
    }

    /**
     * The configured floor (fulmo-forwarder.consent.minimum_strategy): null
     * when unset or empty, the named strategy when valid (trimmed, case
     * folded), and StrictOptin for any other value, so a typo fails closed
     * instead of being ignored.
     */
    public static function minimum(): ?self
    {
        $configured = config('fulmo-forwarder.consent.minimum_strategy');

        if ($configured === null || (is_string($configured) && trim($configured) === '')) {
            return null;
        }

        if (! is_string($configured)) {
            return self::StrictOptin;
        }

        return self::tryFrom(strtolower(trim($configured))) ?? self::StrictOptin;
    }

    /** How strict this regime is: StrictOptin 4 down to Default 0. */
    public function strictness(): int
    {
        return match ($this) {
            self::StrictOptin => 4,
            self::EuStandard => 3,
            self::UsOptout => 2,
            self::NoticeOnly => 1,
            self::Default => 0,
        };
    }

    /** The stricter of this regime and $floor. */
    public function atLeast(self $floor): self
    {
        return $floor->strictness() > $this->strictness() ? $floor : $this;
    }

    /** Whether consent is required before any tier 1 data (the opt-in regimes). */
    public function requiresConsent(): bool
    {
        return $this === self::StrictOptin || $this === self::EuStandard;
    }

    /** The regime for a country and subdivision by the regional rules alone, first match wins. */
    public static function regional(?string $country, ?string $region): self
    {
        $known = self::knownCountry($country);

        if ($known === null || isset(self::set('strict')[$known])) {
            return self::StrictOptin;
        }

        if (isset(self::set('eu')[$known])) {
            return self::EuStandard;
        }

        // No state means it may be an opt-out state, so opt-out rules apply.
        if ($known === 'US' && ($region === null || $region === '' || isset(self::set('usStates')[strtoupper($region)]))) {
            return self::UsOptout;
        }

        if (isset(self::set('notice')[$known])) {
            return self::NoticeOnly;
        }

        return self::Default;
    }

    /**
     * The tier the worker resolves (0 to 2): the stored choice, else the
     * effective strategy's default (resolve(), floor included); GPC caps
     * every US visitor at 1; DNT never changes it.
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
