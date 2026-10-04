<?php

namespace Tests\Unit\Models;

use App\Models\ApiToken;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A token is usable only while it is neither revoked nor expired, and it may
 * only act on the project it was scoped to.
 */
class ApiTokenTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_fresh_token_is_usable_and_covers_every_project(): void
    {
        $token = ApiToken::factory()->make(['project_id' => null]);

        $this->assertTrue($token->isUsable());
        $this->assertTrue($token->coversProject(Project::factory()->make(['id' => 'any-project'])));
    }

    public function test_a_revoked_token_is_not_usable_and_allows_nothing(): void
    {
        $token = ApiToken::factory()->revoked()->make();

        $this->assertFalse($token->isUsable());
        $this->assertFalse($token->allows(ApiToken::SCOPE_READ));
    }

    public function test_an_expired_token_is_not_usable(): void
    {
        $token = ApiToken::factory()->expired()->make();

        $this->assertFalse($token->isUsable());
        $this->assertFalse($token->allows(ApiToken::SCOPE_DEPLOY));
    }

    public function test_allows_only_reports_scopes_the_token_was_granted(): void
    {
        $token = ApiToken::factory()->withScopes([ApiToken::SCOPE_READ])->make();

        $this->assertTrue($token->allows(ApiToken::SCOPE_READ));
        $this->assertFalse($token->allows(ApiToken::SCOPE_PUBLISH));
    }

    public function test_a_project_scoped_token_does_not_cover_another_project(): void
    {
        $project = Project::factory()->make(['id' => 'project-one']);
        $token = ApiToken::factory()->forProject($project)->make();

        $this->assertTrue($token->coversProject($project));
        $this->assertFalse($token->coversProject(Project::factory()->make(['id' => 'project-two'])));
    }
}
