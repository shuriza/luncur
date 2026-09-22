<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('releases', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('project_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('deployment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('configuration');
            $table->string('action', 30);
            $table->text('note')->nullable();
            $table->timestamps();
            $table->index(['project_id', 'created_at']);
        });

        Schema::table('deployments', function (Blueprint $table): void {
            $table->text('note')->nullable();
        });

        Schema::create('project_slugs', function (Blueprint $table): void {
            $table->string('slug', 80)->primary();
            $table->foreignUlid('project_id')->constrained()->cascadeOnDelete();
        });

        Schema::create('operations', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('project_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('actor_id')->constrained('users')->cascadeOnDelete();
            $table->string('idempotency_key', 120);
            $table->string('action', 50);
            $table->char('fingerprint', 64);
            $table->string('status', 20)->default('succeeded');
            $table->json('result');
            $table->timestamps();
            $table->unique(['actor_id', 'idempotency_key']);
        });

        Schema::create('activity_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('project_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 50);
            $table->json('details');
            $table->timestamps();
            $table->index(['project_id', 'created_at']);
        });

        Schema::table('projects', function (Blueprint $table): void {
            $table->renameColumn('current_deployment_id', 'working_deployment_id');
        });

        Schema::table('projects', function (Blueprint $table): void {
            $table->foreignUlid('published_release_id')->nullable()->after('working_deployment_id')
                ->constrained('releases')->nullOnDelete();
            $table->unsignedBigInteger('lock_version')->default(0);
            $table->json('configuration')->nullable();
            $table->timestamp('suspended_at')->nullable();
            $table->string('suspension_reason')->nullable();
            $table->softDeletes();
        });

        $configuration = json_encode(['routing' => 'static', 'not_found' => null], JSON_THROW_ON_ERROR);

        foreach (DB::table('projects')->orderBy('id')->cursor() as $project) {
            DB::table('project_slugs')->insert(['slug' => $project->slug, 'project_id' => $project->id]);

            $releaseId = null;
            if ($project->is_published && $project->working_deployment_id !== null) {
                $releaseId = (string) Str::ulid();
                DB::table('releases')->insert([
                    'id' => $releaseId,
                    'project_id' => $project->id,
                    'deployment_id' => $project->working_deployment_id,
                    'actor_id' => null,
                    'configuration' => $configuration,
                    'action' => 'migration',
                    'note' => 'Rilis aktif sebelum pemisahan ruang kerja.',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            DB::table('projects')->where('id', $project->id)->update([
                'configuration' => $configuration,
                'published_release_id' => $releaseId,
            ]);
        }

        Schema::table('projects', function (Blueprint $table): void {
            $table->dropColumn('is_published');
        });
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table): void {
            $table->boolean('is_published')->default(false);
        });

        DB::table('projects')->whereNotNull('published_release_id')->update(['is_published' => true]);

        Schema::table('projects', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('published_release_id');
            $table->dropColumn(['lock_version', 'configuration', 'suspended_at', 'suspension_reason', 'deleted_at']);
            $table->renameColumn('working_deployment_id', 'current_deployment_id');
        });

        Schema::table('deployments', function (Blueprint $table): void {
            $table->dropColumn('note');
        });

        Schema::dropIfExists('activity_events');
        Schema::dropIfExists('operations');
        Schema::dropIfExists('project_slugs');
        Schema::dropIfExists('releases');
    }
};
