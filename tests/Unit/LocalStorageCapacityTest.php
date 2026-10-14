<?php

namespace Tests\Unit;

use App\Contracts\StorageCapacity;
use App\Services\HealthCheckService;
use App\Services\LocalStorageCapacity;
use App\Services\ProjectBackupService;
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
        };

        // Refusing an upload because the store would not guess is worse than
        // accepting one and failing loudly if it really overflows.
        $this->assertTrue($this->roomWith($unknown, 1_000_000));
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
        };

        $this->app->instance(StorageCapacity::class, $readonly);

        $checks = app(HealthCheckService::class)->report()['checks'];

        // Plenty of free space means nothing when the store refuses writes.
        $this->assertSame('down', $checks['storage']['status']);
        $this->assertFalse(app(HealthCheckService::class)->ready($checks));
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
        };

        $this->assertFalse($this->roomWith($tiny, 1_000_000));
    }

    private function roomWith(StorageCapacity $capacity, int $bytes): bool
    {
        $this->app->instance(StorageCapacity::class, $capacity);

        return app(ProjectBackupService::class)->hasRoomFor($bytes);
    }
}
