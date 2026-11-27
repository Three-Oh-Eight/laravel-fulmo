<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * One proof-of-consent record on its way to Fulmo's consent webhook. Written
 * by the consent-log endpoint, sent and retried by the fulmo:forward-consent command
 * (scheduled every minute).
 *
 * `payload` is the record exactly as Fulmo receives it inside
 * `{"events": [payload]}`; there is no IP in it. `webhook_id` is the delivery
 * id, the same on every retry. Pending means neither forwarded_at nor
 * rejected_at is set. A row goes retention_days after it was forwarded or
 * refused for good; a pending row waits for Fulmo, but at most
 * pending_retention_days.
 *
 * @property int $id
 * @property string $webhook_id
 * @property array<string, mixed> $payload
 * @property int $attempts
 * @property Carbon|null $next_attempt_at
 * @property int|null $last_status
 * @property string|null $last_error
 * @property Carbon|null $forwarded_at
 * @property Carbon|null $rejected_at
 * @property Carbon|null $created_at
 */
#[Fillable(['webhook_id', 'payload', 'attempts', 'next_attempt_at', 'last_status', 'last_error', 'forwarded_at', 'rejected_at'])]
class ConsentOutbox extends Model
{
    use MassPrunable;

    public const UPDATED_AT = null;

    protected $table = 'consent_outbox';

    /**
     * Whether the outbox holds consent.outbox_cap pending rows or more: while
     * Fulmo is unreachable the outbox only grows, so above the cap nothing
     * more is written (the endpoint answers 503 and the banner retries).
     */
    public static function full(): bool
    {
        return static::query()->pending()->count() >= (int) config('fulmo-forwarder.consent.outbox_cap', 50000);
    }

    /**
     * Store one record for delivery under a fresh delivery id.
     *
     * @param  array<string, mixed>  $record
     */
    public static function enqueue(array $record): static
    {
        return static::query()->create([
            'webhook_id' => (string) Str::uuid(),
            'payload' => $record,
        ]);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'attempts' => 'integer',
            'last_status' => 'integer',
            'next_attempt_at' => 'datetime',
            'forwarded_at' => 'datetime',
            'rejected_at' => 'datetime',
        ];
    }

    /**
     * Not yet forwarded and not refused for good.
     *
     * @param  Builder<self>  $query
     */
    public function scopePending(Builder $query): void
    {
        $query->whereNull('forwarded_at')->whereNull('rejected_at');
    }

    /**
     * Pending and due.
     *
     * @param  Builder<self>  $query
     */
    public function scopeDue(Builder $query): void
    {
        $query->pending()
            ->where(fn (Builder $due) => $due->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()));
    }

    /**
     * Settled rows after retention_days, and undelivered rows after
     * pending_retention_days (Fulmo unreachable that long; the outbox must
     * not grow without bound).
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        $settled = now()->subDays((int) config('fulmo-forwarder.consent.retention_days', 30));
        $stale = now()->subDays((int) config('fulmo-forwarder.consent.pending_retention_days', 14));

        return static::query()->where(fn (Builder $old) => $old
            ->where('forwarded_at', '<', $settled)
            ->orWhere('rejected_at', '<', $settled)
            ->orWhere(fn (Builder $pending) => $pending
                ->whereNull('forwarded_at')
                ->whereNull('rejected_at')
                ->where('created_at', '<', $stale)));
    }
}
