<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Outbound deployment webhooks.
 *
 * The secret is stored in plaintext, unlike API tokens: the server must be able
 * to recompute the HMAC on every delivery, so a hash would make the signature
 * impossible. It is shown once in the UI and can be rotated by regenerating it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table): void {
            $table->string('webhook_url', 2048)->nullable()->after('configuration');
            $table->string('webhook_secret', 64)->nullable()->after('webhook_url');
        });
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table): void {
            $table->dropColumn(['webhook_url', 'webhook_secret']);
        });
    }
};
