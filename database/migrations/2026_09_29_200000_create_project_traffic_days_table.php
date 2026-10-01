<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_traffic_days', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('project_id')->constrained()->cascadeOnDelete();
            $table->date('day');
            $table->string('path', 512);
            $table->unsignedBigInteger('views')->default(0);
            $table->unique(['project_id', 'day', 'path']);
            $table->index(['project_id', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_traffic_days');
    }
};
