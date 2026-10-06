<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Remembers when an account was last told its storage is nearly full.
 *
 * Without a marker the notice is either sent on every revision (spam) or never,
 * so the column makes "tell them once per crossing" expressible. It is nullable
 * because most accounts have never crossed the threshold, and cleared when
 * usage drops back below it so a later crossing warns again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('storage_warned_at')->nullable()->after('email_verified_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('storage_warned_at');
        });
    }
};
