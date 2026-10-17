<?php

namespace Tests\Feature;

use App\Jobs\ProcessDeploymentJob;
use App\Models\Deployment;
use App\Models\User;
use App\Services\ContentDisk;
use App\Services\ContentStore;
use App\Services\DeploymentCommitter;
use App\Services\DeploymentDiffService;
use App\Services\LocalWorkspace;
use App\Services\ProjectBackupService;
use App\Services\ProjectReleaseService;
use App\Services\ProjectService;
use App\Services\SiteDeploymentService;
use App\Services\SiteReadinessService;
use App\Services\StorageAreas;
use App\Services\StorageMaintenanceService;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;
use Throwable;
use ZipArchive;

class ObjectStorageWorkflowTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $temporaryFiles = [];

    private bool $objectStorageEnabled = false;

    private const BUCKET_EXISTS_CODES = [
        'BucketAlreadyExists',
        'BucketAlreadyOwnedByYou',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        if (! $this->serverIsListening()) {
            $this->markTestSkipped(
                'Server S3 kompatibel tidak berjalan di '.($this->endpoint())
                .' — jalankan moto_server untuk menguji alur object storage.',
            );
        }

        $this->createBucketIfMissing();
        config(['luncur.content_disk' => 'luncur-object-test']);
        Storage::forgetDisk('luncur-object-test');
        $this->objectStorageEnabled = true;
        $this->clearBucket();
    }

    protected function tearDown(): void
    {
        if ($this->objectStorageEnabled) {
            $this->clearBucket();
            config(['luncur.content_disk' => 'local']);
            Storage::forgetDisk('luncur-object-test');
        }

        foreach ($this->temporaryFiles as $path) {
            @unlink($path);
        }

        parent::tearDown();
    }

    public function test_object_storage_runs_revision_serving_mutation_restore_and_backup_workflows(): void
    {
        $owner = User::factory()->create();
        $project = app(ProjectService::class)->create($owner, 'Object Site', 'object-site');
        $store = app(ContentStore::class);
        $committer = app(DeploymentCommitter::class);
        $deployments = app(SiteDeploymentService::class);

        $stagingBefore = File::directories(StorageAreas::workspacePath(StorageAreas::STAGING));

        $first = $deployments->deployUpload($project, $owner, $this->zipUpload([
            'index.html' => '<h1>Original</h1>',
            'about.html' => '<p>About</p>',
            'assets/site.css' => 'body { color: red; }',
        ]));
        $prefix = $committer->prefix($project, $first);
        $keys = $store->files($prefix);
        sort($keys);

        $this->assertSame([
            $prefix.'/about.html',
            $prefix.'/assets/site.css',
            $prefix.'/index.html',
        ], $keys);
        $this->assertSame('<h1>Original</h1>', $store->readRequired($store->fileKey($prefix, 'index.html')));

        // The upload workspace must be consumed by the publish: leaving it
        // behind accumulates a full copy of every site under `staging/`.
        $this->assertSame(
            $stagingBefore,
            File::directories(StorageAreas::workspacePath(StorageAreas::STAGING)),
            'Publish object storage meninggalkan workspace staging.',
        );
        $this->assertTrue(app(SiteReadinessService::class)->report($first)['ready']);

        app(ProjectReleaseService::class)->publish(
            $project->fresh(),
            $owner,
            $first,
            ['routing' => 'static', 'not_found' => null],
            $project->fresh()->lock_version,
        );

        $this->get('/s/object-site/')->assertOk()->assertSee('Original');
        $this->get('/s/object-site/assets/site.css')->assertOk()->assertSee('red');

        $index = $first->files()->where('path', 'index.html')->firstOrFail();
        $edited = $deployments->deployEdit(
            project: $project->fresh(),
            base: $first->fresh(),
            actor: $owner,
            file: $index,
            content: '<h1>Edited</h1>',
            expectedVersion: $project->fresh()->lock_version,
        );

        $editedPrefix = $committer->prefix($project, $edited);
        $this->assertSame(
            '<h1>Edited</h1>',
            $store->readRequired($store->fileKey($editedPrefix, 'index.html')),
        );

        $diff = app(DeploymentDiffService::class)->diff($project, $first, $edited, 'index.html');
        $this->assertSame('modified', $diff['status']);
        $this->assertSame('text', $diff['mode']);
        $this->assertSame(['<h1>Original</h1>'], $diff['beforeLines']);
        $this->assertSame(['<h1>Edited</h1>'], $diff['afterLines']);

        $withAsset = $deployments->addBinaryFiles(
            project: $project->fresh(),
            actor: $owner,
            expectedVersion: $project->fresh()->lock_version,
            contents: ['assets/logo.svg' => '<svg>logo</svg>'],
        );
        $assetPrefix = $committer->prefix($project, $withAsset);
        $this->assertSame(
            '<svg>logo</svg>',
            $store->readRequired($store->fileKey($assetPrefix, 'assets/logo.svg')),
        );

        app(ProjectReleaseService::class)->publish(
            $project->fresh(),
            $owner,
            $withAsset,
            ['routing' => 'static', 'not_found' => null],
            $project->fresh()->lock_version,
        );
        $assetResponse = $this->get('/s/object-site/assets/logo.svg');
        $assetResponse->assertOk();
        $this->assertSame('<svg>logo</svg>', $assetResponse->streamedContent());

        $restored = app(ProjectReleaseService::class)->restoreToWorking(
            project: $project->fresh(),
            actor: $owner,
            source: $first,
            paths: null,
            expectedVersion: $project->fresh()->lock_version,
        );
        $restoredPrefix = $committer->prefix($project, $restored);
        $this->assertSame(
            '<h1>Original</h1>',
            $store->readRequired($store->fileKey($restoredPrefix, 'index.html')),
        );

        // Restoring creates working content only; the published object remains
        // the edited revision until the pointer is moved deliberately.
        $this->get('/s/object-site/')->assertOk()->assertSee('Edited');
        app(ProjectReleaseService::class)->publish(
            $project->fresh(),
            $owner,
            $restored,
            ['routing' => 'static', 'not_found' => null],
            $project->fresh()->lock_version,
        );
        $this->get('/s/object-site/')->assertOk()->assertSee('Original');

        $archive = app(ProjectBackupService::class)->export($project->fresh(), $restored);
        $this->temporaryFiles[] = $archive;
        $this->assertFileExists($archive);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($archive) === true);
        try {
            $this->assertSame('<h1>Original</h1>', $zip->getFromName('files/index.html'));
            $this->assertNotFalse($zip->getFromName('luncur-backup.json'));
        } finally {
            $zip->close();
        }

        $importer = User::factory()->create();
        $imported = app(ProjectBackupService::class)->import(
            $importer,
            new UploadedFile($archive, 'object-backup.zip', 'application/zip', UPLOAD_ERR_OK, true),
        );
        $importedDeployment = $imported->workingDeployment;
        $this->assertInstanceOf(Deployment::class, $importedDeployment);
        $importedPrefix = $committer->prefix($imported, $importedDeployment);
        $this->assertSame(
            '<h1>Original</h1>',
            $store->readRequired($store->fileKey($importedPrefix, 'index.html')),
        );
    }

    public function test_object_storage_parks_retries_reaps_and_prunes_without_local_content_paths(): void
    {
        $owner = User::factory()->create();
        $project = app(ProjectService::class)->create($owner, 'Queue Site', 'queue-site');
        $store = app(ContentStore::class);
        $deployments = app(SiteDeploymentService::class);

        $job = ProcessDeploymentJob::dispatchUpload(
            project: $project,
            actor: $owner,
            upload: $this->zipUpload(['index.html' => '<h1>Queued</h1>']),
        );
        $this->assertTrue($store->exists($job->storedPath));
        $job->handle($deployments);
        $this->assertFalse($store->exists($job->storedPath));
        $this->assertTrue(Deployment::findOrFail($job->deploymentId)->isReady());

        $failed = $deployments->createProcessingDeployment(
            project: $project->fresh(),
            actor: $owner,
            source: 'upload',
            originalName: 'broken.zip',
            expectedVersion: null,
            note: null,
            reservedSize: 100,
        );
        $failedKey = $store->incomingPrefix().'/broken-'.$failed->id.'.zip';
        $store->write($failedKey, 'not a zip archive');
        $failedJob = new ProcessDeploymentJob($failed->id, $owner->id, $failedKey, 'broken.zip');

        try {
            $failedJob->handle($deployments);
            $this->fail('A malformed queued archive must fail.');
        } catch (Throwable) {
            $this->assertTrue($store->exists($failedKey));
            $this->assertTrue($failed->fresh()->isFailed());
        }

        $failedJob->failed(new RuntimeException('retry limit reached'));
        $this->assertFalse($store->exists($failedKey));

        $stale = $deployments->createProcessingDeployment(
            project: $project->fresh(),
            actor: $owner,
            source: 'upload',
            originalName: 'stale.zip',
            expectedVersion: null,
            note: null,
            reservedSize: 100,
        );
        $stalePrefix = app(DeploymentCommitter::class)->prefix($project, $stale);
        $store->write($store->fileKey($stalePrefix, 'index.html'), 'stale');
        $stale->forceFill(['heartbeat_at' => now()->subSeconds(ProcessDeploymentJob::STALE_AFTER_SECONDS + 1)])->save();

        $this->assertSame(1, ProcessDeploymentJob::reapStale());
        $this->assertTrue($stale->fresh()->isFailed());
        $this->assertFalse($store->hasFiles($stalePrefix));

        $orphanPrefix = $store->deploymentPrefix('orphan-project', 'orphan-deployment');
        $store->write($store->fileKey($orphanPrefix, 'index.html'), 'orphan');

        $workspace = app(LocalWorkspace::class);
        $staleWorkspace = $workspace->makeDirectory(StorageAreas::STAGING);
        $staleArchive = $workspace->makeTemporaryFile(StorageAreas::EXPORTS, 'stale-');
        touch($staleWorkspace, time() - 7200);
        touch($staleArchive, time() - 7200);

        $report = app(StorageMaintenanceService::class)->inspect();
        $this->assertContains($orphanPrefix, $report['orphan_directories']);
        $this->assertContains($staleWorkspace, $report['stale_staging']);
        $staleExports = array_map(
            fn (string $path): string => str_replace('\\', '/', $path),
            $report['stale_exports'],
        );
        $this->assertContains(str_replace('\\', '/', $staleArchive), $staleExports);

        $result = app(StorageMaintenanceService::class)->prune(0);
        $this->assertGreaterThanOrEqual(3, $result['removed']);
        $this->assertFalse($store->hasFiles($orphanPrefix));
        $this->assertDirectoryDoesNotExist($staleWorkspace);
        $this->assertFileDoesNotExist($staleArchive);
    }

    /** @param array<string, string> $files */
    private function zipUpload(array $files): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'luncur-object-zip-');
        if ($path === false) {
            throw new RuntimeException('Test ZIP tidak dapat dibuat.');
        }

        $this->temporaryFiles[] = $path;
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Test ZIP tidak dapat dibuka.');
        }

        foreach ($files as $name => $contents) {
            $zip->addFromString($name, $contents);
        }
        $zip->close();

        return new UploadedFile($path, 'site.zip', 'application/zip', UPLOAD_ERR_OK, true);
    }

    private function clearBucket(): void
    {
        $disk = ContentDisk::disk();
        $files = $disk->allFiles('');
        if ($files !== []) {
            $disk->delete($files);
        }
    }

    private function createBucketIfMissing(): void
    {
        $disk = (array) config('filesystems.disks.luncur-object-test', []);
        $client = new S3Client([
            'version' => 'latest',
            'region' => (string) ($disk['region'] ?? 'us-east-1'),
            'endpoint' => (string) ($disk['endpoint'] ?? ''),
            'use_path_style_endpoint' => (bool) ($disk['use_path_style_endpoint'] ?? false),
            'credentials' => [
                'key' => (string) ($disk['key'] ?? ''),
                'secret' => (string) ($disk['secret'] ?? ''),
            ],
        ]);

        try {
            $client->createBucket(['Bucket' => (string) ($disk['bucket'] ?? '')]);
        } catch (S3Exception $exception) {
            if (! in_array($exception->getAwsErrorCode(), self::BUCKET_EXISTS_CODES, true)) {
                throw $exception;
            }
        }
    }

    private function serverIsListening(): bool
    {
        $parts = parse_url($this->endpoint());
        $host = (string) ($parts['host'] ?? '127.0.0.1');
        $port = (int) ($parts['port'] ?? 80);
        $socket = @fsockopen($host, $port, $errno, $errstr, 1);

        if ($socket === false) {
            return false;
        }

        fclose($socket);

        return true;
    }

    private function endpoint(): string
    {
        return (string) env('S3_OBJECT_TEST_ENDPOINT', 'http://127.0.0.1:5000');
    }
}
