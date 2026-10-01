<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The billing boundary.
 *
 * `users.plan` stays the plan an operator assigns directly. This migration adds
 * a provider-neutral subscription record so payment state is tracked separately
 * from that assignment, an event log so a webhook can be delivered twice
 * without applying twice, and override columns so an operator can pin an
 * entitlement during an incident and later clear it.
 *
 * No provider is named here: `provider` is whatever string an integration uses,
 * and `customer_id`/`subscription_id` are the provider's own opaque identifiers,
 * never parsed by this application.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscriptions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 32);
            $table->string('customer_id', 191)->nullable();
            $table->string('subscription_id', 191)->nullable();
            $table->string('plan', 20);
            $table->string('status', 20)->default('active');
            $table->timestamp('current_period_end')->nullable();
            $table->timestamp('grace_ends_at')->nullable();
            $table->timestamp('canceled_at')->nullable();
            $table->timestamps();

            $table->index('user_id');
            // One record per provider subscription. A null id is allowed and
            // does not collide, so a manual/unlinked record can exist.
            $table->unique(['provider', 'subscription_id']);
        });

        Schema::create('subscription_events', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('provider', 32);
            $table->string('event_id', 191);
            $table->timestamp('processed_at');
            $table->timestamps();

            // The idempotency key: a redelivered webhook hits this unique index
            // and is recognised as already applied.
            $table->unique(['provider', 'event_id']);
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->string('entitlement_override', 20)->nullable();
            $table->string('entitlement_override_reason', 255)->nullable();
            $table->foreignId('entitlement_override_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('entitlement_override_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('entitlement_override_by');
            $table->dropColumn([
                'entitlement_override',
                'entitlement_override_reason',
                'entitlement_override_at',
            ]);
        });

        Schema::dropIfExists('subscription_events');
        Schema::dropIfExists('subscriptions');
    }
};
