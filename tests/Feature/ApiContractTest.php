<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Operation;
use App\Models\Project;
use App\Models\User;
use App\Services\ProjectAccessService;
use App\Services\ProjectReleaseService;
use App\Services\ProjectService;
use App\Services\SiteDeploymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

/**
 * The JSON contract a CI pipeline observes from the outside.
 *
 * Every case here is written from the pipeline's point of view: what a repeated
 * key does, when a publish is refused, and which body the published site
 * serves. None of them reach into the controller.
 */
class ApiContractTest extends TestCase
{
    use RefreshDatabase;

    private string $testStoragePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->testStoragePath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'luncur-api-'.bin2hex(random_bytes(12));
        File::ensureDirectoryExists($this->testStoragePath);
        $this->app->useStoragePath($this->testStoragePath);
        config(['filesystems.disks.local.root' => $this->testStoragePath.DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'private']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->testStoragePath);

        parent::tearDown();
    }

    private function makeProject(User $owner, string $name, string $slug): Project
    {
        return app(ProjectService::class)->create($owner, $name, $slug);
    }

    private function htmlUpload(string $contents, string $name = 'index.html'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'luncur-api-html-');
        file_put_contents($path, $contents);

        return new UploadedFile($path, $name, 'text/html', UPLOAD_ERR_OK, true);
    }

    /** @param array<string, string> $files */
    private function zipUpload(array $files): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'luncur-api-zip-');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach ($files as $name => $contents) {
            $zip->addFromString($name, $contents);
        }

        $zip->close();

        return new UploadedFile($path, 'site.zip', 'application/zip', UPLOAD_ERR_OK, true);
    }

    /** @param list<string> $scopes */
    private function token(User $owner, Project $project, array $scopes): string
    {
        return app(ProjectAccessService::class)->createToken(
            user: $owner,
            project: $project,
            name: 'CI',
            scopes: $scopes,
            ttlDays: null,
        )['plaintext'];
    }

    /**
     * A pipeline that republishes without repeating the configuration must not
     * silently drop the custom 404 document the previous release captured.
     */
    public function test_an_api_republish_without_configuration_keeps_the_inherited_not_found_document(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Warisan', 'warisan');
        $token = $this->token($owner, $project, [ApiToken::SCOPE_DEPLOY, ApiToken::SCOPE_PUBLISH]);

        $deployment = app(SiteDeploymentService::class)->deployUpload(
            $project,
            $owner,
            $this->zipUpload([
                'index.html' => '<h1>Beranda</h1>',
                '404.html' => '<h1>Tidak ditemukan</h1>',
            ]),
        );

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/projects/'.$project->id.'/publish', [
                'deployment_id' => $deployment->id,
                'configuration' => ['not_found' => '404.html'],
            ])
            ->assertOk();

        $this->get('/s/warisan/hilang')->assertNotFound()->assertSee('Tidak ditemukan');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/projects/'.$project->id.'/publish', [
                'deployment_id' => $deployment->id,
            ])
            ->assertOk();

        $this->assertSame('404.html', $project->fresh()->servingConfiguration()['not_found']);
        $this->get('/s/warisan/hilang')->assertNotFound()->assertSee('Tidak ditemukan');
    }

    /**
     * An inherited document that the target revision no longer contains stops
     * being the 404 page instead of failing the publish.
     */
    public function test_an_api_republish_drops_an_inherited_not_found_document_the_revision_lacks(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Hilang', 'hilang');
        $token = $this->token($owner, $project, [ApiToken::SCOPE_DEPLOY, ApiToken::SCOPE_PUBLISH]);

        $first = app(SiteDeploymentService::class)->deployUpload(
            $project,
            $owner,
            $this->zipUpload([
                'index.html' => '<h1>Beranda</h1>',
                '404.html' => '<h1>Tidak ditemukan</h1>',
            ]),
        );

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/projects/'.$project->id.'/publish', [
                'deployment_id' => $first->id,
                'configuration' => ['not_found' => '404.html'],
            ])
            ->assertOk();

        $second = app(SiteDeploymentService::class)->deployUpload(
            $project,
            $owner,
            $this->htmlUpload('<h1>Beranda baru</h1>'),
        );

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/projects/'.$project->id.'/publish', [
                'deployment_id' => $second->id,
            ])
            ->assertOk();

        $this->assertNull($project->fresh()->servingConfiguration()['not_found']);
    }

    /**
     * Suspension stops publication, exactly as it does on the dashboard. A
     * suspended site still accepts uploads and still reports its status.
     */
    public function test_publishing_through_the_api_is_refused_while_the_project_is_suspended(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Tangguh', 'tangguh');
        $token = $this->token($owner, $project, [
            ApiToken::SCOPE_READ,
            ApiToken::SCOPE_DEPLOY,
            ApiToken::SCOPE_PUBLISH,
        ]);

        $deployment = app(SiteDeploymentService::class)->deployUpload(
            $project,
            $owner,
            $this->htmlUpload('<h1>Beranda</h1>'),
        );

        $project->refresh();
        app(ProjectReleaseService::class)->suspend($project, $owner, 'Penyalahgunaan.');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/projects/'.$project->id.'/publish', [
                'deployment_id' => $deployment->id,
            ])
            ->assertForbidden()
            ->assertJsonStructure(['message']);

        $this->assertNull($project->fresh()->published_release_id);
        $this->assertSame(0, $project->fresh()->releases()->count());

        // Suspension blocks publication, not uploads or reads.
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/projects/'.$project->id.'/deployments', [
                'upload' => $this->htmlUpload('<h1>Perbaikan</h1>'),
            ])
            ->assertCreated();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/projects/'.$project->id)
            ->assertOk();
    }

    public function test_queued_api_deployment_returns_processing_and_exposes_status(): void
    {
        config(['luncur.queue_deployments' => true, 'queue.default' => 'database']);
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Antrean API', 'antrean-api');
        $token = $this->token($owner, $project, [ApiToken::SCOPE_DEPLOY]);

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/projects/'.$project->id.'/deployments', [
                'upload' => $this->htmlUpload('<h1>Antre</h1>'),
            ])
            ->assertStatus(202)
            ->assertJsonPath('status', 'processing');

        $deploymentId = $response->json('deployment_id');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/projects/'.$project->id.'/deployments/'.$deploymentId)
            ->assertOk()
            ->assertJsonPath('status', 'processing')
            ->assertJsonPath('deployment_id', $deploymentId);
    }

    public function test_api_validation_errors_use_a_stable_envelope(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Validasi', 'validasi');
        $token = $this->token($owner, $project, [ApiToken::SCOPE_DEPLOY]);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/projects/'.$project->id.'/deployments', [])
            ->assertStatus(422)
            ->assertJsonPath('error', 'validation_error')
            ->assertJsonPath('status', 422)
            ->assertJsonStructure(['message', 'error', 'status', 'errors' => ['upload']]);
    }

    public function test_api_auth_errors_use_a_stable_envelope(): void
    {
        $this->getJson('/api/projects/not-a-project')
            ->assertUnauthorized()
            ->assertJsonPath('status', 401)
            ->assertJsonPath('error', 'request_error')
            ->assertJsonStructure(['message', 'error', 'status']);
    }

    /**
     * An unauthenticated attacker shares the pipeline's address, so its traffic
     * must not spend the quota of the pipeline behind that address.
     */
    public function test_anonymous_requests_do_not_consume_an_authenticated_pipelines_quota(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Anonim', 'anonim');
        $token = $this->token($owner, $project, [ApiToken::SCOPE_READ]);

        for ($attempt = 0; $attempt < 60; $attempt++) {
            $this->getJson('/api/projects/'.$project->id)->assertUnauthorized();
        }

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/projects/'.$project->id)
            ->assertOk();
    }

    /**
     * Two pipelines on the same runner address each keep their own quota, and
     * the limit itself still applies to the actor that spends it.
     */
    public function test_the_api_quota_belongs_to_the_actor_not_the_address(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Satu', 'satu');
        $token = $this->token($owner, $project, [ApiToken::SCOPE_READ]);

        $other = User::factory()->create();
        $otherProject = $this->makeProject($other, 'Dua', 'dua');
        $otherToken = $this->token($other, $otherProject, [ApiToken::SCOPE_READ]);

        for ($attempt = 0; $attempt < 60; $attempt++) {
            $this->withHeader('Authorization', 'Bearer '.$token)
                ->getJson('/api/projects/'.$project->id)
                ->assertOk();
        }

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/projects/'.$project->id)
            ->assertStatus(429);

        $this->withHeader('Authorization', 'Bearer '.$otherToken)
            ->getJson('/api/projects/'.$otherProject->id)
            ->assertOk();
    }

    /**
     * The fingerprint is the archive contents, so a pipeline that renames its
     * artifact between attempts still replays instead of colliding.
     */
    public function test_the_same_bytes_under_a_different_filename_replay(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Sidik', 'sidik');
        $token = $this->token($owner, $project, [ApiToken::SCOPE_DEPLOY]);

        $first = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/projects/'.$project->id.'/deployments', [
                'upload' => $this->htmlUpload('<h1>Sama</h1>', 'index.html'),
                'idempotency_key' => 'run-7',
            ])
            ->assertCreated();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/projects/'.$project->id.'/deployments', [
                'upload' => $this->htmlUpload('<h1>Sama</h1>', 'artifacts/site.html'),
                'idempotency_key' => 'run-7',
            ])
            ->assertOk()
            ->assertJsonPath('deployment_id', $first->json('deployment_id'));

        $this->assertSame(1, $project->fresh()->deployments()->count());
    }

    /**
     * Different bytes under the same key stay a collision: replaying them would
     * report success for content that was never stored.
     */
    public function test_different_bytes_under_the_same_key_are_still_a_collision(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Benturan', 'benturan');
        $token = $this->token($owner, $project, [ApiToken::SCOPE_DEPLOY]);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/projects/'.$project->id.'/deployments', [
                'upload' => $this->htmlUpload('<h1>Satu</h1>'),
                'idempotency_key' => 'run-8',
            ])
            ->assertCreated();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/projects/'.$project->id.'/deployments', [
                'upload' => $this->htmlUpload('<h1>Dua</h1>'),
                'idempotency_key' => 'run-8',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('idempotency_key');

        $this->assertSame(1, $project->fresh()->deployments()->count());
    }

    public function test_a_deployment_is_replayed_even_if_the_operation_ledger_was_not_written(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Ledger gap', 'ledger-gap');
        $token = $this->token($owner, $project, [ApiToken::SCOPE_DEPLOY]);
        $bytes = '<h1>Sudah tersimpan</h1>';
        $upload = $this->htmlUpload($bytes);
        $fingerprint = (string) hash_file('sha256', $upload->getRealPath());

        app(SiteDeploymentService::class)->deployUpload(
            project: $project,
            actor: $owner,
            upload: $upload,
            idempotencyKey: 'ledger-gap',
            idempotencyFingerprint: $fingerprint,
        );

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/projects/'.$project->id.'/deployments', [
                'upload' => $this->htmlUpload($bytes),
                'idempotency_key' => 'ledger-gap',
            ])
            ->assertOk()
            ->assertJsonPath('status', 'ready');

        $this->assertSame(1, $project->fresh()->deployments()->count());
    }

    /**
     * Two requests can pass the replay check together; the loser of the unique
     * index must be answered with the stored result, never a 500.
     */
    public function test_a_concurrent_duplicate_ledger_write_returns_the_stored_result(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Balap', 'balap');
        $token = $this->token($owner, $project, [ApiToken::SCOPE_DEPLOY]);

        $stored = [
            'deployment_id' => (string) Str::ulid(),
            'file_count' => 1,
            'total_size' => 14,
            'status' => 'ready',
        ];

        // Simulate the race: the competing request records its ledger row
        // between this request's replay check and its own write.
        Operation::creating(function () use ($project, $owner, $stored): void {
            DB::table('operations')->insert([
                'id' => (string) Str::ulid(),
                'project_id' => $project->id,
                'actor_id' => $owner->id,
                'idempotency_key' => 'race-1',
                'action' => 'deploy',
                'fingerprint' => hash('sha256', '<h1>Balapan</h1>'),
                'status' => Operation::STATUS_SUCCEEDED,
                'result' => json_encode($stored, JSON_THROW_ON_ERROR),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/projects/'.$project->id.'/deployments', [
                'upload' => $this->htmlUpload('<h1>Balapan</h1>'),
                'idempotency_key' => 'race-1',
            ])
            ->assertOk()
            ->assertJsonPath('deployment_id', $stored['deployment_id']);

        $this->assertDatabaseCount('operations', 1);
    }

    /**
     * A failed attempt is recorded, and its key is terminal.
     *
     * Without the row, a pipeline retrying the same key looks like a first
     * attempt and re-sends bytes that already failed. Replaying the failure as
     * a success would be worse: it would report 200 for a revision that was
     * never stored.
     */
    public function test_a_failed_operation_is_recorded_and_its_key_cannot_replay_as_success(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Gagal', 'gagal');
        $token = $this->token($owner, $project, [ApiToken::SCOPE_DEPLOY]);
        $headers = ['Authorization' => 'Bearer '.$token];

        // A valid ZIP with no index.html passes request validation and then
        // fails inside the service, which is where the ledger row is written.
        $this->withHeaders($headers)
            ->post('/api/projects/'.$project->id.'/deployments', [
                'upload' => $this->zipUpload(['catatan.txt' => 'tidak ada index']),
                'idempotency_key' => 'run-fail',
            ])
            ->assertStatus(422);

        $this->assertDatabaseHas('operations', [
            'project_id' => $project->id,
            'idempotency_key' => 'run-fail',
            'status' => Operation::STATUS_FAILED,
        ]);

        // The same key now refuses to pretend it succeeded.
        $this->withHeaders($headers)
            ->postJson('/api/projects/'.$project->id.'/deployments', [
                'upload' => $this->zipUpload(['lain.txt' => 'tetap tidak ada index']),
                'idempotency_key' => 'run-fail',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('idempotency_key');
    }
}
