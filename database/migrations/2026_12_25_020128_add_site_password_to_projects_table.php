<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional visitor password for a published site.
 *
 * The column stores a bcrypt hash. The plaintext is never written, and a null
 * value means the published site stays public, which is the existing contract.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table): void {
            $table->string('site_password')->nullable()->after('webhook_secret');
        });
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table): void {
            $table->dropColumn('site_password');
        });
    }
};
