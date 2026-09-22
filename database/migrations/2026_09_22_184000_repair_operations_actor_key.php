<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Repair the `operations` foreign key.
 *
 * An earlier revision of the release-workspace migration declared
 * `actor_id` with a bare `constrained()`, which guessed the table name `actors`.
 * The file was corrected, but a database that already ran the broken version
 * keeps the wrong reference: SQLite stores the foreign key inside the table
 * definition, so editing the migration afterwards changes nothing.
 *
 * The symptom is severe and late — the very first idempotent API call fails
 * with `no such table: main.actors` — so it is worth repairing rather than
 * asking every existing install to start over.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! $this->actorKeyIsBroken()) {
            return;
        }

        // The unique index name is global in SQLite, so it is added only after
        // the old table is gone.
        Schema::create('operations_rebuilt', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('project_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('actor_id')->constrained('users')->cascadeOnDelete();
            $table->string('idempotency_key', 120);
            $table->string('action', 50);
            $table->char('fingerprint', 64);
            $table->string('status', 20)->default('succeeded');
            $table->json('result');
            $table->timestamps();
        });

        // Existing idempotency records are worth keeping: they are what makes a
        // retried pipeline request a replay instead of a second deployment.
        DB::statement(
            'insert into operations_rebuilt (id, project_id, actor_id, idempotency_key, action, fingerprint, status, result, created_at, updated_at) '
            .'select id, project_id, actor_id, idempotency_key, action, fingerprint, status, result, created_at, updated_at from operations',
        );

        Schema::drop('operations');
        Schema::rename('operations_rebuilt', 'operations');

        Schema::table('operations', function (Blueprint $table): void {
            $table->unique(['actor_id', 'idempotency_key']);
        });
    }

    public function down(): void
    {
        // The previous state was a defect; there is nothing to restore.
    }

    /**
     * Ask the database what the key actually references, rather than trusting
     * the migration files — they are exactly what was wrong.
     */
    private function actorKeyIsBroken(): bool
    {
        if (! Schema::hasTable('operations')) {
            return false;
        }

        if (DB::connection()->getDriverName() === 'sqlite') {
            foreach (DB::select("pragma foreign_key_list('operations')") as $key) {
                if ($key->from === 'actor_id') {
                    return $key->table !== 'users';
                }
            }

            return false;
        }

        try {
            $keys = Schema::getForeignKeys('operations');
        } catch (Throwable) {
            return false;
        }

        foreach ($keys as $key) {
            if (in_array('actor_id', $key['columns'], true)) {
                return $key['foreign_table'] !== 'users';
            }
        }

        return false;
    }
};
