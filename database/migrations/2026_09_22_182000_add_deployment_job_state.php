<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deployments', function (Blueprint $table): void {
            // Estimated size held by an in-flight job, so concurrent uploads
            // cannot both pass the quota check.
            $table->unsignedBigInteger('reserved_size')->default(0)->after('total_size');
            $table->string('status', 20)->default('ready')->after('source');
            $table->string('failure_reason')->nullable()->after('status');
            $table->timestamp('heartbeat_at')->nullable()->after('failure_reason');
            $table->index(['project_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('deployments', function (Blueprint $table): void {
            $table->dropIndex(['project_id', 'status']);
            $table->dropColumn(['reserved_size', 'status', 'failure_reason', 'heartbeat_at']);
        });
    }
};
