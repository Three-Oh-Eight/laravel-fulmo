<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Consent;

use ThreeOhEight\Fulmo\Fulmo;
use ThreeOhEight\Fulmo\Recording\Recording;

/**
 * The optional consent categories, and the ones this site offers
 * (fulmo-forwarder.consent.categories), the way fulmo-edge
 * `DomainConfig::offered_categories` reads a site's list: canonical order,
 * unknown ids and duplicates ignored, a missing or non-array value meaning
 * everything but marketing and recordings (`rec`: heatmaps, form analytics
 * and session replay), which are offered only when the site lists them;
 * `rec` also needs at least one recording switched on.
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

        // Memoised per request (`fulmo.categories`), never across requests;
        // the fingerprint makes a config change within one request recompute.
        return RequestMemo::remember(
            'fulmo.categories',
            serialize([$configured, $never, self::recordingFingerprint()]),
            static fn (): array => array_values(array_filter(
                self::ALL,
                static fn (string $id): bool => in_array($id, $configured, true)
                    && ! in_array($id, $never, true)
                    && ($id !== 'rec' || self::anyRecordingEnabled()),
            )),
        );
    }

    /** The recording and tracker switches `rec` depends on, so the memo notices a change. */
    private static function recordingFingerprint(): string
    {
        return serialize([
            config('fulmo-forwarder.heatmap.enabled'),
            config('fulmo-forwarder.forms.enabled'),
            config('fulmo-forwarder.replay.enabled'),
            config('fulmo-forwarder.enabled'),
        ]);
    }

    /**
     * Whether at least one recording can happen (Fulmo::recordingEnabled(),
     * which includes the tracker switch): `rec` is offered only then, so no
     * visitor is asked to consent to recordings that are all switched off.
     */
    private static function anyRecordingEnabled(): bool
    {
        $fulmo = app(Fulmo::class);

        foreach (Recording::cases() as $recording) {
            if ($fulmo->recordingEnabled($recording)) {
                return true;
            }
        }

        return false;
    }

    public static function isOffered(string $id): bool
    {
        return in_array($id, self::offered(), true);
    }
}
