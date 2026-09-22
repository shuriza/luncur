<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Scope the API idempotency ledger to a project.
 *
 * The key was unique per actor alone, so one CI pipeline deploying several sites
 * could not reuse its own pipeline id as the key: the second project's request
 * was rejected as "this key was already used for a different request". The same
 * key for a different project is a different operation and must be recorded as
 * one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('operations', function (Blueprint $table): void {
            $table->dropUnique('operations_actor_id_idempotency_key_unique');
        });

        Schema::table('operations', function (Blueprint $table): void {
            $table->unique(['project_id', 'actor_id', 'idempotency_key']);
        });
    }

    public function down(): void
    {
        Schema::table('operations', function (Blueprint $table): void {
            $table->dropUnique('operations_project_id_actor_id_idempotency_key_unique');
        });

        Schema::table('operations', function (Blueprint $table): void {
            $table->unique(['actor_id', 'idempotency_key']);
        });
    }
};
