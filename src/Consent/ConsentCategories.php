<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Consent;

/**
 * The optional consent categories, and the ones this site offers
 * (fulmo-forwarder.consent.categories), the way fulmo-edge
 * `DomainConfig::offered_categories` reads a site's list: canonical order,
 * unknown ids and duplicates ignored, a missing or non-array value meaning
 * everything but marketing and recordings (`rec`: heatmaps, form analytics
 * and session replay), which are offered only when the site lists them.
 * `core` is implied and never listed.
 *
 * fulmo-forwarder.consent.never_offered names categories this site never
 * collects: they are left out whatever the categories list says. They stay
 * in ALL because ALL is Fulmo's flag vocabulary: the consent-log record and
 * the tracker's consent_flags still carry them, always as 0.
 */
final class ConsentCategories
{
    /** Every optional category, in canonical order. */
    public const array ALL = ['a', 'sd', 'om', 'dl', 'utm', 'mk', 'rec'];

    /** Offered when a site configures nothing: all but marketing and recordings. */
    public const array DEFAULT = ['a', 'sd', 'om', 'dl', 'utm'];

    /**
     * @return list<string>
     */
    public static function offered(): array
    {
        $configured = config('fulmo-forwarder.consent.categories');
        $configured = is_array($configured) ? $configured : self::DEFAULT;

        $never = config('fulmo-forwarder.consent.never_offered');
        $never = is_array($never) ? $never : [];

        return array_values(array_filter(
            self::ALL,
            static fn (string $id): bool => in_array($id, $configured, true) && ! in_array($id, $never, true),
        ));
    }

    public static function isOffered(string $id): bool
    {
        return in_array($id, self::offered(), true);
    }
}
