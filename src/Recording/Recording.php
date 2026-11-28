<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Recording;

/**
 * The three recording features a site can forward to Fulmo. The value is the
 * beacon path under the tracker prefix (POST {prefix}/hm|fa|sr) and, with a
 * leading slash, the `endpoint` Fulmo sees in every envelope.
 */
enum Recording: string
{
    case Heatmap = 'hm';
    case Forms = 'fa';
    case Replay = 'sr';

    /** The config block under fulmo-forwarder: heatmap, forms or replay. */
    public function configKey(): string
    {
        return match ($this) {
            self::Heatmap => 'heatmap',
            self::Forms => 'forms',
            self::Replay => 'replay',
        };
    }

    /** The beacon route path relative to the tracker prefix, without a slash. */
    public function routePath(): string
    {
        return $this->value;
    }

    /** The `endpoint` field of the envelope: /hm, /fa or /sr. */
    public function endpoint(): string
    {
        return '/'.$this->value;
    }

    /** Fulmo's webhook path this feature is delivered to. */
    public function webhookPath(): string
    {
        return match ($this) {
            self::Heatmap => '/webhook/heatmap',
            self::Forms => '/webhook/forms',
            self::Replay => '/webhook/sessions',
        };
    }

    /** The vendored script in the package's public folder. */
    public function scriptFile(): string
    {
        return match ($this) {
            self::Heatmap => 'fulmo-heatmap.min.js',
            self::Forms => 'fulmo-forms.min.js',
            self::Replay => 'fulmo-replay.min.js',
        };
    }

    /** The circuit breaker flag of this feature, apart from the one for events and proofs. */
    public function circuitKey(): string
    {
        return 'fulmo-forwarder:circuit-open:'.$this->value;
    }

    /** The rate limiter name of the beacon route. */
    public function limiter(): string
    {
        return 'fulmo-'.$this->configKey();
    }

    /** The default request body limit in bytes when config sets none. */
    public function defaultMaxBodyBytes(): int
    {
        return match ($this) {
            self::Heatmap, self::Forms => 65_536,
            self::Replay => 1_000_000,
        };
    }

    /**
     * Fulmo's body cap in bytes for a source delivery of this feature; a
     * larger body is answered 413 there and lost.
     */
    public function fulmoMaxBodyBytes(): int
    {
        return match ($this) {
            self::Heatmap, self::Forms => 98_304,
            self::Replay => 1_114_112,
        };
    }
}
