<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\User;
use App\Services\SiteDeploymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use ZipArchive;

class ProjectWorkflowTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $temporaryFiles = [];

    private string $testStoragePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->testStoragePath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'luncur-tests-'.bin2hex(random_bytes(12));
        File::ensureDirectoryExists($this->testStoragePath);
        $this->app->useStoragePath($this->testStoragePath);
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $path) {
            @unlink($path);
        }

        File::deleteDirectory($this->testStoragePath);

        parent::tearDown();
    }

    public function test_user_can_publish_zip_and_root_relative_assets_are_scoped_to_project(): void
    {
        $user = User::factory()->create();
        $upload = $this->zipUpload([
            'index.html' => '<link rel="stylesheet" href="/assets/site.css"><h1>Halo</h1>',
            'assets/site.css' => 'body{background:url("/assets/pixel.svg")}',
            'assets/pixel.svg' => '<svg xmlns="http://www.w3.org/2000/svg"/>',
            'assets/site.js' => 'document.body.dataset.loaded = "yes";',
        ]);

        $response = $this->actingAs($user)->post(route('projects.store'), [
            'name' => 'Katalog Kopi',
            'slug' => 'katalog-kopi',
            'upload' => $upload,
        ]);

        $project = Project::query()->where('slug', 'katalog-kopi')->firstOrFail();
        $response->assertRedirect(route('projects.show', $project));
        $this->assertSame(4, $project->currentDeployment()->firstOrFail()->file_count);

        $this->get('/s/katalog-kopi/')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Security-Policy')
            ->assertSee('href="/s/katalog-kopi/assets/site.css"', escape: false);

        $this->get('/s/katalog-kopi/assets/site.css')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/css; charset=UTF-8')
            ->assertSee('url("/s/katalog-kopi/assets/pixel.svg")', escape: false);

        $this->get('/s/katalog-kopi/assets/site.js')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/javascript; charset=UTF-8');
    }

    public function test_archive_path_traversal_is_rejected_without_leaving_a_project(): void
    {
        $user = User::factory()->create();
        $upload = $this->zipUpload([
            'index.html' => '<h1>Aman</h1>',
            '../outside.txt' => 'escape',
        ]);

        $this->actingAs($user)
            ->from('/dashboard')
            ->post(route('projects.store'), [
                'name' => 'Arsip Berbahaya',
                'slug' => 'arsip-berbahaya',
                'upload' => $upload,
            ])
            ->assertRedirect('/dashboard')
            ->assertSessionHasErrors('upload');

        $this->assertDatabaseMissing('projects', ['slug' => 'arsip-berbahaya']);
        $this->assertFileDoesNotExist(storage_path('app/private/outside.txt'));
    }

    public function test_project_owner_can_edit_into_new_deployment_and_rollback(): void
    {
        $user = User::factory()->create();
        $project = $user->projects()->create([
            'name' => 'Portofolio',
            'slug' => 'portofolio',
            'is_published' => true,
        ]);
        $service = app(SiteDeploymentService::class);
        $first = $service->deployUpload($project, $user, $this->htmlUpload('<h1>Versi satu</h1>'));
        $file = $first->files->firstWhere('path', 'index.html');

        $this->actingAs($user)
            ->put(route('files.update', [$project, $file]), ['content' => '<h1>Versi dua</h1>'])
            ->assertRedirect();

        $project->refresh();
        $this->assertNotSame($first->id, $project->current_deployment_id);
        $this->get('/s/portofolio/')->assertOk()->assertSee('Versi dua');
        $this->assertStringContainsString(
            'Versi satu',
            File::get($service->directory($project, $first).DIRECTORY_SEPARATOR.'index.html'),
        );

        $this->actingAs($user)
            ->post(route('deployments.rollback', [$project, $first]))
            ->assertRedirect();

        $this->get('/s/portofolio/')->assertOk()->assertSee('Versi satu');
    }

    public function test_other_users_cannot_manage_a_project(): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();
        $project = $owner->projects()->create([
            'name' => 'Milik Pemilik',
            'slug' => 'milik-pemilik',
            'is_published' => true,
        ]);

        $this->actingAs($intruder)->get(route('projects.show', $project))->assertForbidden();
        $this->actingAs($intruder)->delete(route('projects.destroy', $project))->assertForbidden();
        $this->assertDatabaseHas('projects', ['id' => $project->id]);
    }

    #[DataProvider('unsafeArchivePaths')]
    public function test_windows_unsafe_archive_paths_are_rejected(string $path): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson(route('projects.store'), [
            'name' => 'Unsafe archive',
            'slug' => 'unsafe-archive',
            'upload' => $this->zipUpload(['index.html' => '<h1>Safe</h1>', $path => 'unsafe']),
        ])->assertUnprocessable()->assertJsonValidationErrors('upload');

        $this->assertDatabaseMissing('projects', ['slug' => 'unsafe-archive']);
        $this->assertSame([], File::directories(storage_path('app/private/staging')));
    }

    public static function unsafeArchivePaths(): array
    {
        return [
            'alternate data stream' => ['index.html:payload'],
            'reserved device' => ['assets/NUL.txt'],
            'reserved port' => ['assets/COM1.js'],
            'drive relative path' => ['C:outside.txt'],
            'ambiguous trailing space' => ['assets/.. /outside.txt'],
            'ambiguous trailing dot' => ['assets./outside.txt'],
            'invalid Windows character' => ['assets/bad?.txt'],
            'backslash traversal' => ['..\outside.txt'],
        ];
    }

    public function test_archive_file_directory_collisions_are_validation_errors(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson(route('projects.store'), [
            'name' => 'Collision',
            'slug' => 'collision',
            'upload' => $this->zipUpload([
                'index.html' => '<h1>Safe</h1>',
                'assets' => 'not a directory',
                'ASSETS/site.css' => 'body{}',
            ]),
        ])->assertUnprocessable()->assertJsonValidationErrors('upload');

        $this->assertDatabaseMissing('projects', ['slug' => 'collision']);
    }

    public function test_preview_and_nested_indexes_resolve_relative_assets(): void
    {
        $user = User::factory()->create();
        $project = $user->projects()->create(['name' => 'Preview', 'slug' => 'preview', 'is_published' => true]);
        app(SiteDeploymentService::class)->deployUpload($project, $user, $this->zipUpload([
            'index.html' => '<!doctype html><html><head><title>Home</title></head><body><img src="pixel.svg"></body></html>',
            'pixel.svg' => '<svg xmlns="http://www.w3.org/2000/svg"/>',
            'docs/index.html' => '<!doctype html><html><head></head><body><img src="pixel.svg"></body></html>',
            'docs/pixel.svg' => '<svg xmlns="http://www.w3.org/2000/svg"/>',
        ]));

        $preview = $this->actingAs($user)->get(route('projects.preview', $project))->assertRedirect();
        $previewUrl = rtrim($preview->headers->get('Location'), '/').'/';
        $prefix = parse_url($previewUrl, PHP_URL_PATH);
        Auth::logout();
        $this->get($previewUrl)->assertOk()->assertSee('<base href="'.$prefix.'">', escape: false);
        $this->get($previewUrl.'docs')
            ->assertOk()->assertSee('<base href="'.$prefix.'docs/">', escape: false);
        $this->get($previewUrl.'docs/')
            ->assertOk()->assertSee('<base href="'.$prefix.'docs/">', escape: false);
        $this->get($previewUrl.'docs/pixel.svg')->assertOk();
        $this->get('/s/preview/docs/')
            ->assertOk()->assertSee('<base href="/s/preview/docs/">', escape: false);
    }

    public function test_wrapped_archive_with_backslash_paths_publishes(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('projects.store'), [
            'name' => 'Windows export',
            'slug' => 'windows-export',
            'upload' => $this->zipUpload([
                'site\index.html' => '<h1>Windows export</h1>',
                'site\assets\style.css' => 'body{color:red}',
            ]),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->get('/s/windows-export/assets/style.css')->assertOk();
    }

    public function test_deep_wrapped_htm_index_preserves_an_existing_relative_base(): void
    {
        $user = User::factory()->create();
        $project = $user->projects()->create(['name' => 'Export', 'slug' => 'export', 'is_published' => true]);
        app(SiteDeploymentService::class)->deployUpload($project, $user, $this->zipUpload([
            'export/dist/INDEX.HTM' => '<!doctype html><html><head><base href="./assets/"></head><body><img src="pixel.svg"></body></html>',
            'export/dist/assets/pixel.svg' => '<svg xmlns="http://www.w3.org/2000/svg"/>',
            'export/dist/docs/page.html' => '<a href="#section">Jump</a><h1 id="section">Section</h1>',
        ]));

        $this->get('/s/export')->assertOk()->assertSee('href="/s/export/./assets/"', escape: false);
        $this->get('/s/export/assets/pixel.svg')->assertOk();
        $this->get('/s/export/docs/page.html')->assertOk()
            ->assertSee('<base href="/s/export/docs/page.html">', escape: false);
    }

    public function test_preview_capabilities_expire_reject_tampering_and_pin_the_deployment(): void
    {
        $user = User::factory()->create();
        $project = $user->projects()->create(['name' => 'Draft', 'slug' => 'draft', 'is_published' => false]);
        $service = app(SiteDeploymentService::class);
        $service->deployUpload($project, $user, $this->zipUpload([
            'index.html' => '<h1>First draft</h1><script type="module" src="app.js"></script>',
            'app.js' => 'document.body.dataset.loaded = "yes";',
        ]));
        $preview = $this->actingAs($user)->get(route('projects.preview', $project))->assertRedirect();
        $previewUrl = rtrim($preview->headers->get('Location'), '/').'/';
        $service->deployUpload($project, $user, $this->htmlUpload('<h1>Second draft</h1>'));
        Auth::logout();

        $this->get('/s/draft')->assertNotFound();
        $this->get(route('projects.preview', $project))->assertRedirect(route('login'));
        $this->get($previewUrl)->assertOk()->assertSee('First draft')->assertDontSee('Second draft');
        $this->get($previewUrl.'app.js')->assertOk()
            ->assertHeader('Content-Type', 'text/javascript; charset=UTF-8')
            ->assertHeader('Access-Control-Allow-Origin', '*');
        $this->get(rtrim($previewUrl, '/').'tampered/')->assertNotFound();
        $this->travel(15)->minutes();
        $this->get($previewUrl)->assertNotFound();
        $this->get($previewUrl.'app.js')->assertNotFound();
    }

    public function test_deleting_an_account_removes_all_its_deployments_but_preserves_other_sites(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $project = $user->projects()->create(['name' => 'Mine', 'slug' => 'mine', 'is_published' => true]);
        $otherProject = $otherUser->projects()->create(['name' => 'Other', 'slug' => 'other', 'is_published' => true]);
        $service = app(SiteDeploymentService::class);
        $first = $service->deployUpload($project, $user, $this->htmlUpload('<h1>Old</h1>'));
        $second = $service->deployUpload($project, $user, $this->htmlUpload('<h1>New</h1>'));
        $other = $service->deployUpload($otherProject, $otherUser, $this->htmlUpload('<h1>Other owner</h1>'));

        $this->actingAs($user)->delete(route('profile.destroy'), ['password' => 'password'])
            ->assertRedirect('/')->assertSessionHasNoErrors();

        $this->assertDirectoryDoesNotExist($service->directory($project, $first));
        $this->assertDirectoryDoesNotExist($service->directory($project, $second));
        $this->assertDatabaseMissing('projects', ['id' => $project->id]);
        $this->assertFileExists($service->directory($otherProject, $other).DIRECTORY_SEPARATOR.'index.html');
        $this->get('/s/other')->assertOk()->assertSee('Other owner');
    }

    public function test_html_fragments_are_accepted_for_new_projects_and_revisions(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('projects.store'), [
            'name' => 'HTML fragment',
            'slug' => 'html-fragment',
            'upload' => $this->htmlUpload('<h1>First fragment</h1>'),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $project = Project::where('slug', 'html-fragment')->firstOrFail();
        $this->post(route('deployments.store', $project), [
            'upload' => $this->htmlUpload('<h1>Revised fragment</h1>'),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->get('/s/html-fragment')->assertOk()->assertSee('Revised fragment');
    }

    public function test_binary_or_invalid_utf8_text_files_cannot_break_or_enter_the_editor(): void
    {
        $user = User::factory()->create();
        $project = $user->projects()->create(['name' => 'Binary', 'slug' => 'binary', 'is_published' => true]);
        $deployment = app(SiteDeploymentService::class)->deployUpload($project, $user, $this->zipUpload([
            'index.html' => '<h1>Home</h1>',
            'binary.txt' => "hello\0binary",
            'invalid.txt' => "hello\xFF",
        ]));

        foreach (['binary.txt', 'invalid.txt'] as $path) {
            $file = $deployment->files->firstWhere('path', $path);
            $this->actingAs($user)->get(route('projects.show', ['project' => $project, 'file' => $file->id]))
                ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('selectedFile.editable', false)
                ->where('selectedFile.content', null)
                );
            $this->putJson(route('files.update', [$project, $file]), ['content' => 'replacement'])->assertNotFound();
        }
    }

    public function test_editor_preserves_whitespace_and_can_save_an_empty_file(): void
    {
        $user = User::factory()->create();
        $project = $user->projects()->create(['name' => 'Editor', 'slug' => 'editor', 'is_published' => true]);
        $service = app(SiteDeploymentService::class);
        $deployment = $service->deployUpload($project, $user, $this->zipUpload([
            'index.html' => '<h1>Home</h1>',
            'notes.txt' => 'original',
        ]));
        $file = $deployment->files->firstWhere('path', 'notes.txt');

        foreach (["  first line\n  second line\n", ''] as $content) {
            $this->actingAs($user)->putJson(route('files.update', [$project, $file]), ['content' => $content])
                ->assertRedirect()->assertSessionHasNoErrors();
            $project->refresh();
            $file = $project->currentDeployment->files->firstWhere('path', 'notes.txt');
            $this->assertSame($content, File::get($service->directory($project, $project->currentDeployment).DIRECTORY_SEPARATOR.'notes.txt'));
        }

        $this->putJson(route('files.update', [$project, $file]), [])->assertUnprocessable()
            ->assertJsonValidationErrors('content');
    }

    public function test_service_rejects_uploads_above_the_upload_size_limit(): void
    {
        $user = User::factory()->create();
        $project = $user->projects()->create(['name' => 'Large', 'slug' => 'large', 'is_published' => true]);
        $upload = $this->htmlUpload('<h1>Large</h1>');
        $handle = fopen($upload->getPathname(), 'c');
        ftruncate($handle, SiteDeploymentService::MAX_UPLOAD_BYTES + 1);
        fclose($handle);
        clearstatcache(true, $upload->getPathname());

        $this->expectException(ValidationException::class);
        app(SiteDeploymentService::class)->deployUpload($project, $user, $upload);
    }

    public function test_download_preserves_raw_historical_files_without_publishing_a_draft(): void
    {
        $owner = User::factory()->create();
        $project = $owner->projects()->create([
            'name' => 'Cadangan', 'slug' => 'cadangan', 'is_published' => false,
        ]);
        $contents = [
            'index.html' => "  <link href=\"/assets/site.css\" rel=\"stylesheet\"><h1>Awal</h1>\n",
            'assets/site.css' => 'body{background:url("/assets/pixel.bin")}',
            'assets/pixel.bin' => "\x00\xff\x80\x01",
            'nested/catatan.txt' => '',
        ];
        $service = app(SiteDeploymentService::class);
        $first = $service->deployUpload($project, $owner, $this->zipUpload($contents));
        $current = $service->deployEdit($project, $first, $owner, $first->files->firstWhere('path', 'index.html'), '<h1>Baru</h1>');

        foreach ([$first, $current] as $deployment) {
            $response = $this->actingAs($owner)->get(route('deployments.download', [$project, $deployment]));
            $response->assertOk()->assertDownload($project->slug.'-'.$deployment->id.'.zip')
                ->assertHeader('Content-Type', 'application/zip');
            $this->assertTrue($response->headers->hasCacheControlDirective('private'));
            $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));

            $zip = new ZipArchive;
            $this->assertTrue($zip->open($response->baseResponse->getFile()->getPathname()));
            try {
                $this->assertSame(count($contents), $zip->numFiles);
                foreach ($contents as $path => $content) {
                    $expected = $deployment->is($current) && $path === 'index.html' ? '<h1>Baru</h1>' : $content;
                    $this->assertSame($expected, $zip->getFromName($path), $path);
                }
            } finally {
                $zip->close();
            }

            ob_start();
            try {
                $response->baseResponse->sendContent();
            } finally {
                ob_end_clean();
            }
        }

        $this->assertSame([], File::files(storage_path('app/private/exports')));
        $this->assertSame($current->id, $project->fresh()->current_deployment_id);
        $this->get('/s/cadangan')->assertNotFound();
    }

    public function test_download_rejects_guests_other_owners_and_mismatched_projects(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $project = $owner->projects()->create(['name' => 'Privat', 'slug' => 'privat']);
        $otherProject = $other->projects()->create(['name' => 'Lain', 'slug' => 'lain']);
        $deployment = app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Rahasia</h1>'));
        $url = route('deployments.download', [$project, $deployment]);

        $this->get($url)->assertRedirect(route('login'));
        $this->actingAs($other)->get($url)->assertForbidden();
        $this->actingAs($other)->get(route('deployments.download', [$otherProject, $deployment]))->assertNotFound();
        $this->assertDirectoryDoesNotExist(storage_path('app/private/exports'));
    }

    public function test_download_does_not_return_a_partial_archive_when_a_file_is_missing(): void
    {
        $owner = User::factory()->create();
        $project = $owner->projects()->create(['name' => 'Tidak lengkap', 'slug' => 'tidak-lengkap']);
        $service = app(SiteDeploymentService::class);
        $deployment = $service->deployUpload($project, $owner, $this->zipUpload([
            'index.html' => '<h1>Awal</h1>',
            'z.txt' => 'File hilang',
        ]));
        File::delete($service->directory($project, $deployment).DIRECTORY_SEPARATOR.'z.txt');

        $this->actingAs($owner)->get(route('deployments.download', [$project, $deployment]))->assertNotFound();
        $this->assertSame([], File::files(storage_path('app/private/exports')));
    }

    public function test_comparison_detects_same_size_binary_edits_and_direction_without_changing_active_revision(): void
    {
        $owner = User::factory()->create();
        $project = $owner->projects()->create(['name' => 'Bandingkan', 'slug' => 'bandingkan', 'is_published' => false]);
        $service = app(SiteDeploymentService::class);
        $first = $service->deployUpload($project, $owner, $this->zipUpload([
            'index.html' => '<h1>Tetap</h1>',
            'assets/image.bin' => "\x00\x01",
            '0123' => 'old',
        ]));
        $second = $service->deployUpload($project, $owner, $this->zipUpload([
            'index.html' => '<h1>Tetap</h1>',
            'assets/image.bin' => "\x00\x02",
            '123' => '',
        ]));
        $service->rollback($project, $first);

        $this->actingAs($owner)->get(route('deployments.compare', [$project, $second]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('projects/compare')
            ->where('baseId', $first->id)->where('targetId', $second->id)
            ->where('summary', ['added' => 1, 'modified' => 1, 'removed' => 1, 'unchanged' => 1])
            ->where('changes', [
                ['path' => '0123', 'status' => 'removed', 'beforeSize' => 3, 'afterSize' => null],
                ['path' => '123', 'status' => 'added', 'beforeSize' => null, 'afterSize' => 0],
                ['path' => 'assets/image.bin', 'status' => 'modified', 'beforeSize' => 2, 'afterSize' => 2],
            ]));

        $this->get(route('deployments.compare', ['project' => $project, 'deployment' => $first, 'base' => $second->id]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('changes', [
                ['path' => '0123', 'status' => 'added', 'beforeSize' => null, 'afterSize' => 3],
                ['path' => '123', 'status' => 'removed', 'beforeSize' => 0, 'afterSize' => null],
                ['path' => 'assets/image.bin', 'status' => 'modified', 'beforeSize' => 2, 'afterSize' => 2],
            ]));

        $this->get(route('deployments.compare', ['project' => $project, 'deployment' => $first, 'base' => $first->id]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('changes', [])->where('summary', ['added' => 0, 'modified' => 0, 'removed' => 0, 'unchanged' => 3]));
        $this->assertSame($first->id, $project->fresh()->current_deployment_id);
        $this->get('/s/bandingkan')->assertNotFound();
    }

    public function test_comparison_does_not_expose_other_projects_or_owners(): void
    {
        $owner = User::factory()->create();
        $project = $owner->projects()->create(['name' => 'Satu', 'slug' => 'satu']);
        $otherProject = $owner->projects()->create(['name' => 'Dua', 'slug' => 'dua']);
        $service = app(SiteDeploymentService::class);
        $deployment = $service->deployUpload($project, $owner, $this->htmlUpload('<h1>Satu</h1>'));
        $otherDeployment = $service->deployUpload($otherProject, $owner, $this->htmlUpload('<h1>Dua</h1>'));
        $url = route('deployments.compare', [$project, $deployment]);

        $this->get($url)->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
        $this->actingAs($owner)->get(route('deployments.compare', [$project, $otherDeployment]))->assertNotFound();
        $this->get(route('deployments.compare', ['project' => $project, 'deployment' => $deployment, 'base' => $otherDeployment->id]))->assertNotFound();
        $this->get($url.'?base[]=invalid')->assertNotFound();
    }

    private function htmlUpload(string $contents): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'luncur-html-');
        file_put_contents($path, $contents);
        $this->temporaryFiles[] = $path;

        return new UploadedFile($path, 'index.html', 'text/html', UPLOAD_ERR_OK, true);
    }

    /** @param array<string, string> $files */
    private function zipUpload(array $files): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'luncur-zip-');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach ($files as $name => $contents) {
            $zip->addFromString($name, $contents);
        }

        $zip->close();
        $this->temporaryFiles[] = $path;

        return new UploadedFile($path, 'site.zip', 'application/zip', UPLOAD_ERR_OK, true);
    }
}
