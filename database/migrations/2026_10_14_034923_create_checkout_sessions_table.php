<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per checkout started with a payment provider.
 *
 * The provider hands back a `ref_id` and later calls back with it; that
 * reference is the only thing connecting the callback to an account and a plan,
 * so it has to be recorded on our side before the payment exists. Storing it
 * here — rather than trusting the callback to repeat the user id — is what stops
 * a caller from naming someone else's account.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('checkout_sessions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 32);
            // The reference we sent the provider; unique per provider.
            $table->string('ref_id', 191);
            $table->string('plan', 20);
            $table->unsignedBigInteger('amount');
            $table->string('status', 20)->default('pending');
            $table->string('provider_reference', 191)->nullable();
            // The provider's payment detail (QR string, VA number, expiry) kept
            // so the pending page can show it without a second provider call.
            $table->json('payload')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'ref_id']);
            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('checkout_sessions');
    }
};
