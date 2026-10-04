<?php

namespace Tests\Unit\Models;

use App\Models\Release;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A release carries the routing and 404 document that were live when it was
 * published; an unknown routing value must fall back to `static` rather than
 * being served as a SPA by accident.
 */
class ReleaseTest extends TestCase
{
    use RefreshDatabase;

    public function test_routing_defaults_to_static_and_accepts_spa(): void
    {
        $this->assertSame('static', Release::factory()->make(['configuration' => []])->routing());
        $this->assertSame('spa', Release::factory()->spa()->make()->routing());
        $this->assertSame('static', Release::factory()->make(['configuration' => ['routing' => 'nonsense']])->routing());
    }

    public function test_the_not_found_document_is_null_unless_it_is_a_non_empty_string(): void
    {
        $this->assertNull(Release::factory()->make(['configuration' => []])->notFoundDocument());
        $this->assertNull(Release::factory()->make(['configuration' => ['not_found' => '']])->notFoundDocument());
        $this->assertSame('404.html', Release::factory()->spa()->make()->notFoundDocument());
    }
}
