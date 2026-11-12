<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('deployments', function (Blueprint $table) {
            $table->string('idempotency_key', 120)->nullable()->after('original_name');
            $table->char('idempotency_fingerprint', 64)->nullable()->after('idempotency_key');
            $table->unique(
                ['project_id', 'actor_id', 'idempotency_key'],
                'deployments_api_idempotency_unique',
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('deployments', function (Blueprint $table) {
            $table->dropUnique('deployments_api_idempotency_unique');
            $table->dropColumn(['idempotency_key', 'idempotency_fingerprint']);
        });
    }
};
