<?php

namespace Tests\Feature;

use App\Models\Project;
use Database\Seeders\BrowserFixturesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class BrowserFixturesSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_refuses_production_without_creating_the_fixture_account_or_purging_the_project_on_its_slug(): void
    {
        $customerProject = Project::factory()->create(['slug' => BrowserFixturesSeeder::PROJECT_SLUG]);
        $this->app->instance('env', 'production');

        $refusal = null;
        try {
            $this->artisan('db:seed', ['--class' => BrowserFixturesSeeder::class, '--force' => true, '--no-interaction' => true])->run();
        } catch (RuntimeException $exception) {
            $refusal = $exception;
        }

        $this->assertInstanceOf(RuntimeException::class, $refusal);
        $this->assertDatabaseMissing('users', ['email' => BrowserFixturesSeeder::EMAIL]);
        $this->assertNotSoftDeleted($customerProject);
    }
}
