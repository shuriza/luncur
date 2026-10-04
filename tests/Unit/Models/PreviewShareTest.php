<?php

namespace Tests\Unit\Models;

use App\Models\PreviewShare;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A share link is usable until it is revoked or expires, and the status it
 * reports is the reason a visitor was turned away.
 */
class PreviewShareTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_share_without_expiry_stays_active(): void
    {
        $share = PreviewShare::factory()->withoutExpiry()->make();

        $this->assertTrue($share->isUsable());
        $this->assertSame('active', $share->status());
    }

    public function test_an_expired_share_is_not_usable_and_reports_expired(): void
    {
        $share = PreviewShare::factory()->expired()->make();

        $this->assertFalse($share->isUsable());
        $this->assertSame('expired', $share->status());
    }

    public function test_a_revoked_share_is_not_usable_and_reports_revoked(): void
    {
        $share = PreviewShare::factory()->revoked()->make();

        $this->assertFalse($share->isUsable());
        $this->assertSame('revoked', $share->status());
    }

    public function test_revocation_outranks_an_expired_expiry(): void
    {
        $share = PreviewShare::factory()->expired()->revoked()->make();

        $this->assertSame('revoked', $share->status());
    }
}
