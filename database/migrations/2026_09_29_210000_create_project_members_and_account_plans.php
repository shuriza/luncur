<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_members', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role', 20);
            $table->timestamps();
            $table->unique(['project_id', 'user_id']);
            $table->index(['user_id', 'role']);
        });

        Schema::create('project_invitations', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('email', 255);
            $table->string('role', 20);
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['project_id', 'email']);
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->string('plan', 20)->default('starter');
        });

        // Existing accounts predate plan limits. Preserve their current
        // capacity; only accounts created after this migration start on Starter.
        DB::table('users')->update(['plan' => 'legacy']);
    }

    public function down(): void
    {
        Schema::dropIfExists('project_invitations');
        Schema::dropIfExists('project_members');

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('plan');
        });

    }
};
