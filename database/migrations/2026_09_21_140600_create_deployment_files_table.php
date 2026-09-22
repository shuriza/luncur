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
        Schema::create('deployment_files', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('deployment_id')->constrained()->cascadeOnDelete();
            $table->string('path', 512);
            $table->string('mime_type', 128);
            $table->unsignedBigInteger('size');
            $table->char('sha256', 64);
            $table->boolean('editable')->default(false);
            $table->timestamps();

            $table->unique(['deployment_id', 'path']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('deployment_files');
    }
};
