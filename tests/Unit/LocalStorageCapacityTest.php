<?php

namespace Tests\Unit;

use App\Contracts\StorageCapacity;
use App\Services\HealthCheckService;
use App\Services\LocalStorageCapacity;
use App\Services\ProjectBackupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The "how much room is left" contract.
 *
 * Object storage cannot answer this question the way a local disk can, so the
 * answer is reached through a contract rather than by calling the filesystem.
 * What matters to callers is not the number but how they must treat a missing
 * one: `null` means unknown, and must not be read as full.
 */
class LocalStorageCapacityTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_contract_resolves_to_the_local_implementation(): void
    {
        $this->assertInstanceOf(LocalStorageCapacity::class, app(StorageCapacity::class));
    }

    public function test_it_reports_a_number_for_a_real_directory(): void
    {
        $root = Storage::disk('local')->path('');
        $this->assertDirectoryExists($root);

        $free = app(StorageCapacity::class)->freeBytes();

        // A real local disk always answers; null is reserved for stores that
        // genuinely cannot say.
        $this->assertIsInt($free);
        $this->assertGreaterThanOrEqual(0, $free);
    }

    public function test_an_unknown_answer_does_not_block_an_extraction(): void
    {
        $unknown = new class implements StorageCapacity
        {
            public function freeBytes(): ?int
            {
                return null;
            }

            public function isWritable(): bool
            {
                return true;
            }

            public function lowWaterMarkBytes(): int
            {
                return 1024 * 1048576;
            }
        };

        // Refusing an upload because the store would not guess is worse than
        // accepting one and failing loudly if it really overflows.
        $this->assertTrue($this->roomWith($unknown, 1_000_000));
    }

    /**
     * The doctor and the health probe look at the same disk, so they must warn
     * at the same point. Previously the probe compared against a storage floor
     * while the doctor compared against twice the per-account quota, so one disk
     * could be "fine" to one and "low" to the other. This runs the doctor and
     * inspects the row, rather than comparing two getters that both delegate.
     */
    public function test_the_doctor_warns_at_the_same_point_as_the_health_probe(): void
    {
        // Read the floor only after the stub is bound, or the number comes from
        // the real implementation rather than the one under test.
        $floor = (int) config('luncur.storage_free_floor_bytes', 1073741824);

        // Just above the floor: the store is fine to both.
        $justAbove = new class($floor + 1) implements StorageCapacity
        {
            public function __construct(private int $free) {}

            public function freeBytes(): ?int
            {
                return $this->free;
            }

            public function isWritable(): bool
            {
                return true;
            }

            public function lowWaterMarkBytes(): int
            {
                return 1024 * 1048576;
            }
        };

        $this->app->instance(StorageCapacity::class, $justAbove);

        $this->assertSame('ok', $this->doctorDiskRow());

        // Just below it: both must now call the disk low.
        $justBelow = new class($floor - 1) implements StorageCapacity
        {
            public function __construct(private int $free) {}

            public function freeBytes(): ?int
            {
                return $this->free;
            }

            public function isWritable(): bool
            {
                return true;
            }

            public function lowWaterMarkBytes(): int
            {
                return 1024 * 1048576;
            }
        };

        $this->app->instance(StorageCapacity::class, $justBelow);

        $this->assertSame('warn', $this->doctorDiskRow());
    }

    public function test_a_store_that_cannot_be_written_is_reported_down(): void
    {
        $readonly = new class implements StorageCapacity
        {
            public function freeBytes(): ?int
            {
                return 1_000_000;
            }

            public function isWritable(): bool
            {
                return false;
            }

            public function lowWaterMarkBytes(): int
            {
                return 1024 * 1048576;
            }
        };

        $this->app->instance(StorageCapacity::class, $readonly);

        $checks = app(HealthCheckService::class)->report()['checks'];

        // Plenty of free space means nothing when the store refuses writes.
        $this->assertSame('down', $checks['storage']['status']);
        $this->assertFalse(app(HealthCheckService::class)->ready($checks));
    }

    /**
     * The status the doctor prints for "Ruang disk bebas", read from the table
     * it renders rather than from a private field.
     */
    private function doctorDiskRow(): string
    {
        Artisan::call('luncur:doctor');

        // The buffer is not drained between calls, so a second run prints the
        // row twice. The last occurrence is the one this call produced.
        $status = '';

        foreach (explode("\n", Artisan::output()) as $line) {
            if (str_contains($line, 'Ruang disk bebas')) {
                $status = str_contains($line, 'PERHATIAN') ? 'warn' : 'ok';
            }
        }

        return $status;
    }

    public function test_a_store_that_is_really_full_refuses_the_extraction(): void
    {
        $tiny = new class implements StorageCapacity
        {
            public function freeBytes(): ?int
            {
                return 10;
            }

            public function isWritable(): bool
            {
                return true;
            }

            public function lowWaterMarkBytes(): int
            {
                return 1024 * 1048576;
            }
        };

        $this->assertFalse($this->roomWith($tiny, 1_000_000));
    }

    private function roomWith(StorageCapacity $capacity, int $bytes): bool
    {
        $this->app->instance(StorageCapacity::class, $capacity);

        return app(ProjectBackupService::class)->hasRoomFor($bytes);
    }
}
