<?php

namespace Tests\Unit\Models;

use App\Models\CustomDomain;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Only a verified host may serve, and the record a user must publish is the
 * proof of ownership. An unverified host must not disclose a token that has not
 * been proven.
 */
class CustomDomainTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_a_verified_host_is_served(): void
    {
        $this->assertFalse(CustomDomain::factory()->make()->isServed());
        $this->assertTrue(CustomDomain::factory()->verified()->make()->isServed());
    }

    public function test_the_verification_record_carries_the_project_token(): void
    {
        $domain = CustomDomain::factory()->make(['host' => 'example.test', 'verification_token' => 'abc123']);

        $this->assertSame([
            'type' => 'TXT',
            'name' => '_luncur-verification.example.test',
            'value' => 'luncur-verify=abc123',
        ], $domain->verificationRecord());
    }

    public function test_a_pending_host_publishes_the_token_but_a_verified_host_does_not(): void
    {
        $pending = CustomDomain::factory()->make(['host' => 'example.test', 'verification_token' => 'abc123']);
        $verified = CustomDomain::factory()->verified()->make(['host' => 'example.test', 'verification_token' => 'abc123']);

        $this->assertSame('luncur-verify=abc123', $pending->safeVerificationRecord()['value']);
        $this->assertNull($verified->safeVerificationRecord()['value']);
    }

    public function test_the_custom_record_points_at_the_configured_cname_target(): void
    {
        config(['luncur.custom_domain_target' => 'ingress.luncur.test']);
        $domain = CustomDomain::factory()->make(['host' => 'example.test']);

        $this->assertSame([
            'type' => 'CNAME',
            'name' => 'example.test',
            'value' => 'ingress.luncur.test',
        ], $domain->customVerificationRecord());
    }

    public function test_the_origin_url_is_always_https_and_has_a_root_path(): void
    {
        $domain = CustomDomain::factory()->make(['host' => 'example.test']);

        $this->assertSame('https://example.test/', $domain->originUrl());
        $this->assertSame('https://example.test/halaman', $domain->originUrl('/halaman'));
    }
}
