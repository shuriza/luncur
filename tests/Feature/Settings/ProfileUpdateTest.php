<?php

namespace Tests\Feature\Settings;

use App\Models\Project;
use App\Models\User;
use App\Services\ProjectService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Laravel\Fortify\Features;
use Tests\TestCase;

class ProfileUpdateTest extends TestCase
{
    use RefreshDatabase;

    private string $testStoragePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->testStoragePath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'luncur-profile-'.bin2hex(random_bytes(12));
        File::ensureDirectoryExists($this->testStoragePath);
        $this->app->useStoragePath($this->testStoragePath);
        config(['filesystems.disks.local.root' => $this->testStoragePath.DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'private']);
        Storage::forgetDisk('local');

    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->testStoragePath);

        parent::tearDown();
    }

    public function test_profile_page_is_displayed()
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->get(route('profile.edit'));

        $response->assertOk();
    }

    public function test_profile_information_can_be_updated()
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->patch(route('profile.update'), [
                'name' => 'Test User',
                'email' => 'test@example.com',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('profile.edit'));

        $user->refresh();

        $this->assertSame('Test User', $user->name);
        $this->assertSame('test@example.com', $user->email);
        $this->assertNull($user->email_verified_at);
    }

    public function test_email_verification_status_is_unchanged_when_the_email_address_is_unchanged()
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->patch(route('profile.update'), [
                'name' => 'Test User',
                'email' => $user->email,
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('profile.edit'));

        $this->assertNotNull($user->refresh()->email_verified_at);
    }

    /**
     * The profile form is the only write path outside Fortify, which lower-cases
     * the address. An address stored verbatim here is one no login spelling
     * matches, because login lower-cases what it looks up.
     */
    public function test_a_mixed_case_email_update_is_stored_lower_case_and_still_signs_in()
    {
        $user = User::factory()->create(['email' => 'casetwo@luncur.test']);

        $this->actingAs($user)
            ->patch(route('profile.update'), [
                'name' => $user->name,
                'email' => 'CaseTwo@Luncur.Test',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('casetwo@luncur.test', $user->refresh()->email);

        foreach (['casetwo@luncur.test', 'CaseTwo@Luncur.Test', 'CASETWO@LUNCUR.TEST'] as $spelling) {
            $this->post(route('logout'));

            $this->post(route('login.store'), [
                'email' => $spelling,
                'password' => 'password',
            ]);

            $this->assertAuthenticatedAs($user, 'web');
        }
    }

    public function test_a_mixed_case_email_update_cannot_be_claimed_by_a_second_account()
    {
        $this->skipUnlessFortifyHas(Features::registration());

        $user = User::factory()->create(['email' => 'casetwo@luncur.test']);

        $this->actingAs($user)
            ->patch(route('profile.update'), [
                'name' => $user->name,
                'email' => 'CaseTwo@Luncur.Test',
            ])
            ->assertSessionHasNoErrors();

        $this->post(route('logout'));

        $this->post(route('register.store'), [
            'name' => 'Penyusup',
            'email' => 'casetwo@luncur.test',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertSessionHasErrors('email');

        $this->assertSame(1, User::where('email', 'casetwo@luncur.test')->count());
    }

    public function test_a_profile_update_cannot_claim_an_address_another_account_holds_in_another_case()
    {
        User::factory()->create(['email' => 'Other@Luncur.Test']);
        $user = User::factory()->create(['email' => 'mine@luncur.test']);

        $this->actingAs($user)
            ->patch(route('profile.update'), [
                'name' => $user->name,
                'email' => 'other@luncur.test',
            ])
            ->assertSessionHasErrors('email');

        $this->assertSame('mine@luncur.test', $user->refresh()->email);
    }

    public function test_registration_cannot_claim_an_address_an_existing_account_holds_in_another_case()
    {
        $this->skipUnlessFortifyHas(Features::registration());

        // A row written before the profile path canonicalised its input.
        User::factory()->create(['email' => 'Legacy@Luncur.Test']);

        $this->post(route('register.store'), [
            'name' => 'Penyusup',
            'email' => 'legacy@luncur.test',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertSessionHasErrors('email');

        $this->assertSame(1, User::whereRaw('LOWER(email) = ?', ['legacy@luncur.test'])->count());
    }

    public function test_registration_is_rate_limited()
    {
        $this->skipUnlessFortifyHas(Features::registration());

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post(route('register.store'), [
                'name' => "Pendaftar {$attempt}",
                'email' => "pendaftar{$attempt}@luncur.test",
                'password' => 'password',
                'password_confirmation' => 'password',
            ])->assertRedirect();

            $this->post(route('logout'));
        }

        // The sixth account from one address in an hour is refused outright.
        $this->post(route('register.store'), [
            'name' => 'Pendaftar keenam',
            'email' => 'keenam@luncur.test',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertTooManyRequests();

        $this->assertNull(User::where('email', 'keenam@luncur.test')->first());
    }

    public function test_requesting_a_password_reset_link_is_rate_limited()
    {
        $user = User::factory()->create();

        for ($attempt = 0; $attempt < 6; $attempt++) {
            $this->post(route('password.email'), ['email' => $user->email]);
        }

        $this->post(route('password.email'), ['email' => $user->email])
            ->assertTooManyRequests();
    }

    /**
     * A trashed project keeps its row and its files. The account row cascades
     * the rows away, so the files have to go before that happens.
     */
    public function test_deleting_the_account_removes_the_files_of_trashed_projects()
    {
        $user = User::factory()->create();
        $project = app(ProjectService::class)->create($user, 'Sampah', 'sampah');

        $directory = storage_path("app/private/sites/{$project->id}");
        File::ensureDirectoryExists($directory);
        File::put($directory.DIRECTORY_SEPARATOR.'index.html', '<h1>Sampah</h1>');

        $project->delete();

        $this->actingAs($user)
            ->delete(route('profile.destroy'), ['password' => 'password'])
            ->assertRedirect(route('home'));

        $this->assertDirectoryDoesNotExist($directory);
        $this->assertSame(0, Project::withTrashed()->whereKey($project->id)->count());
    }

    public function test_deleting_the_account_removes_its_sessions_and_pending_password_resets()
    {
        $user = User::factory()->create();

        DB::table('sessions')->insert([
            'id' => 'sesi-lama',
            'user_id' => $user->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'phpunit',
            'payload' => base64_encode(serialize([])),
            'last_activity' => now()->getTimestamp(),
        ]);

        DB::table('password_reset_tokens')->insert([
            'email' => $user->email,
            'token' => 'token-lama',
            'created_at' => now(),
        ]);

        $this->actingAs($user)
            ->delete(route('profile.destroy'), ['password' => 'password'])
            ->assertRedirect(route('home'));

        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
        $this->assertSame(0, DB::table('password_reset_tokens')->where('email', $user->email)->count());
    }

    public function test_user_can_delete_their_account()
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->delete(route('profile.destroy'), [
                'password' => 'password',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('home'));

        $this->assertGuest();
        $this->assertNull($user->fresh());
    }

    public function test_correct_password_must_be_provided_to_delete_account()
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->from(route('profile.edit'))
            ->delete(route('profile.destroy'), [
                'password' => 'wrong-password',
            ]);

        $response
            ->assertSessionHasErrors('password')
            ->assertRedirect(route('profile.edit'));

        $this->assertNotNull($user->fresh());
    }
}
