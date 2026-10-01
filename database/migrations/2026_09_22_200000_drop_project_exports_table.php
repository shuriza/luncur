<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| `project_exports` was scaffolding for a queued export pipeline that was never
| built: no model, route, job or test ever read or wrote it, and the portable
| backup feature it was meant to track streams its archive straight out of
| `ProjectBackupService`. Dropping it keeps the schema matching the code.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('project_exports');
    }

    public function down(): void
    {
        Schema::create('project_exports', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('project_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20)->default('pending');
            $table->string('format_version', 10);
            $table->string('path')->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->string('failure_reason')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });
    }
};
