<?php

namespace Tests\Feature;

use App\Contracts\StorageCapacity;
use App\Services\ContentDisk;
use App\Services\HealthCheckService;
use App\Services\LocalStorageCapacity;
use App\Services\ObjectStorageCapacity;
use App\Services\StorageAreas;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/**
 * The content layer on a store that has no directories.
 *
 * These run against a real S3-compatible server, because the whole point is
 * behaviour that only appears when the driver is not local: `StorageAreas`
 * stops returning paths and starts returning prefixes, and the capacity
 * contract stops pretending it can measure free space.
 *
 * They skip when no server is listening rather than failing, so a machine
 * without the mock still gets a green suite — but they are the reason the
 * driver can be trusted, so they are not skipped silently: the skip message
 * names what is missing.
 */
class ObjectStorageFoundationTest extends TestCase
{
    /**
     * Codes a server returns when the bucket is already there.
     */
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
                .' — jalankan moto_server untuk menguji lapisan object storage.',
            );
        }

        $this->createBucketIfMissing();

        config(['luncur.content_disk' => 'luncur-object-test']);
        Storage::forgetDisk('luncur-object-test');

        $this->beforeApplicationDestroyed(fn () => $this->resetDisk());
    }

    public function test_the_content_disk_is_usable_on_an_object_store(): void
    {
        $this->assertFalse(ContentDisk::isLocal());
        $this->assertSame('luncur-object-test', ContentDisk::name());
        $this->assertTrue(ContentDisk::supportsNonLocal());
        $this->assertTrue(ContentDisk::isUsable());
    }

    /**
     * Legacy path callers stay loud even though the durable content workflow
     * now uses ContentStore for object keys.
     */
    public function test_legacy_content_paths_still_refuse_object_storage(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/ContentStore/');

        StorageAreas::path(StorageAreas::SITES);
    }

    public function test_the_content_disk_reads_and_writes_through_the_driver(): void
    {
        $disk = ContentDisk::disk();

        $disk->put('foundation/probe.txt', 'isi');

        try {
            $this->assertTrue($disk->exists('foundation/probe.txt'));
            $this->assertSame('isi', $disk->get('foundation/probe.txt'));
        } finally {
            $disk->delete('foundation/probe.txt');
        }
    }

    public function test_capacity_resolves_to_the_object_implementation(): void
    {
        $this->assertInstanceOf(ObjectStorageCapacity::class, app(StorageCapacity::class));
        $this->assertNotInstanceOf(LocalStorageCapacity::class, app(StorageCapacity::class));
    }

    /**
     * A bucket cannot be measured, and the contract says so rather than
     * inventing a number. Every caller treats null as "proceed", so guessing
     * zero here would refuse uploads that would have succeeded.
     */
    public function test_an_object_store_reports_free_space_as_unknown(): void
    {
        $this->assertNull(app(StorageCapacity::class)->freeBytes());
    }

    public function test_writability_is_answered_by_trying(): void
    {
        $this->assertTrue(app(StorageCapacity::class)->isWritable());
    }

    public function test_readiness_reports_an_object_store_as_writable(): void
    {
        $report = app(HealthCheckService::class)->report();

        $this->assertSame('ok', $report['checks']['storage']['status']);
        $this->assertSame('dapat ditulis', $report['checks']['storage']['detail']);
    }

    /**
     * The probe must leave nothing behind: it runs on every readiness check,
     * so a key it forgot would accumulate for as long as the instance lives.
     */
    public function test_the_write_probe_leaves_no_key_behind(): void
    {
        app(StorageCapacity::class)->isWritable();

        $left = collect(ContentDisk::disk()->files(''))
            ->filter(fn (string $key) => str_contains($key, 'luncur-write-probe'));

        $this->assertCount(0, $left, 'Probe meninggalkan kunci: '.$left->implode(', '));
    }

    /**
     * The bucket the test disk names, created if the server does not have it.
     *
     * Without this the suite depends on someone having set the server up first,
     * which is exactly the hidden prerequisite that makes a green run
     * meaningless. Creating it here means the server can be thrown away
     * between runs and the tests still stand on their own.
     */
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
            // A bucket that already exists is the common case: the server is
            // long-lived and every test run reuses it.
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

    private function resetDisk(): void
    {
        config(['luncur.content_disk' => 'local']);
        Storage::forgetDisk('luncur-object-test');
    }
}
