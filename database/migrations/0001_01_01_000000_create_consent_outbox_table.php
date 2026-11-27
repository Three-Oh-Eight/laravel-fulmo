<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Proof-of-consent records waiting for, or already delivered to, Fulmo's
 * consent webhook (ThreeOhEight\Fulmo\Models\ConsentOutbox, sent by
 * fulmo:forward-consent).
 *
 * `payload` is the record exactly as Fulmo receives it; it has no field that
 * could hold an IP. `webhook_id` is the X-Webhook-Id, the same on every retry
 * so Fulmo overwrites instead of duplicating.
 *
 * An app that already has this table (from an earlier forwarder) keeps it:
 * up() leaves an existing table alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('consent_outbox')) {
            return;
        }

        Schema::create('consent_outbox', function (Blueprint $table): void {
            $table->id();
            $table->uuid('webhook_id');
            $table->json('payload');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->unsignedSmallInteger('last_status')->nullable();
            $table->string('last_error', 255)->nullable();
            $table->timestamp('forwarded_at')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique('webhook_id', 'consent_outbox_webhook_id_unique');
            $table->index(['forwarded_at', 'rejected_at', 'next_attempt_at'], 'consent_outbox_pending_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('consent_outbox');
    }
};
