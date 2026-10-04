<?php

namespace Tests\Unit\Models;

use App\Models\Deployment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A revision's status is what gates publish and restore in the UI, so each
 * predicate must match exactly one status.
 */
class DeploymentTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_status_matches_only_its_own_predicate(): void
    {
        $processing = Deployment::factory()->processing()->make();
        $ready = Deployment::factory()->make();
        $failed = Deployment::factory()->failed()->make();

        $this->assertTrue($processing->isProcessing());
        $this->assertFalse($processing->isReady());
        $this->assertFalse($processing->isFailed());

        $this->assertTrue($ready->isReady());
        $this->assertFalse($ready->isProcessing());
        $this->assertFalse($ready->isFailed());

        $this->assertTrue($failed->isFailed());
        $this->assertFalse($failed->isReady());
        $this->assertFalse($failed->isProcessing());
    }

    public function test_sizes_are_cast_to_integers(): void
    {
        $deployment = Deployment::factory()->make([
            'file_count' => '3',
            'total_size' => '2048',
            'reserved_size' => '512',
        ]);

        $this->assertSame(3, $deployment->file_count);
        $this->assertSame(2048, $deployment->total_size);
        $this->assertSame(512, $deployment->reserved_size);
    }
}
