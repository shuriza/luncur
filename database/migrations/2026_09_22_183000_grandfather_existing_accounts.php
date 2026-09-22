<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Verification was configured in Fortify but never enforceable, because the
 * user model did not implement MustVerifyEmail. Accounts that existed before
 * enforcement therefore never had the opportunity to verify, so they are
 * grandfathered instead of being locked out. Accounts created afterwards must
 * verify.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')
            ->whereNull('email_verified_at')
            ->update(['email_verified_at' => now()]);
    }

    public function down(): void
    {
        // Verification state is not reversible without inventing data.
    }
};
