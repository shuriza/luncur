<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\Release;
use App\Models\User;
use App\Services\ProjectReleaseService;
use App\Services\ProjectService;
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
        $this->assertSame(4, $project->workingDeployment()->firstOrFail()->file_count);

        $this->publishWorking($project, $user);
        $page = $this->get('/s/katalog-kopi/')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Security-Policy');

        // Root-relative URLs are rewritten under a prefix pinned to this exact
        // deployment, so a later publish cannot mix two revisions mid-load.
        $prefix = $this->assetPrefix($page->getContent());
        $this->assertStringStartsWith('/v/'.$project->id.'/', $prefix);
        $this->assertStringContainsString($prefix.'assets/site.css', $page->getContent());

        $this->get($prefix.'assets/site.css')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/css; charset=UTF-8')
            ->assertSee('url("'.$prefix.'assets/pixel.svg")', escape: false);

        $this->get($prefix.'assets/site.js')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/javascript; charset=UTF-8');

        // Convenience paths under the project slug still work for assets.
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

    /**
     * Root-relative URLs in `srcset`, in a `style` attribute, and in a <style>
     * block are rewritten like any other reference.
     *
     * The injected <base href> cannot rescue them: an origin-absolute path
     * ignores the base, so every one of these resolved to the app root and 404'd.
     */
    public function test_root_relative_urls_are_rewritten_in_srcset_and_inline_css(): void
    {
        $user = User::factory()->create();
        $upload = $this->zipUpload([
            'index.html' => implode('', [
                '<img srcset="/img/1x.png 1x, /img/2x.png 2x" src="/img/1x.png" alt="a">',
                '<div style="background:url(/img/attr.png)"></div>',
                '<style>body{background:url("/img/block.png")}</style>',
            ]),
            'img/1x.png' => 'satu',
            'img/2x.png' => 'dua',
            'img/attr.png' => 'attr',
            'img/block.png' => 'block',
        ]);

        $this->actingAs($user)->post(route('projects.store'), [
            'name' => 'Gambar',
            'slug' => 'gambar',
            'upload' => $upload,
        ]);

        $project = Project::query()->where('slug', 'gambar')->firstOrFail();
        $this->publishWorking($project, $user);

        $page = $this->get('/s/gambar/')->assertOk();
        $prefix = $this->assetPrefix($page->getContent());

        $this->assertStringContainsString(
            'srcset="'.$prefix.'img/1x.png 1x, '.$prefix.'img/2x.png 2x"',
            $page->getContent(),
        );
        $this->assertStringContainsString(
            'style="background:url('.$prefix.'img/attr.png)"',
            $page->getContent(),
        );
        $this->assertStringContainsString(
            'body{background:url("'.$prefix.'img/block.png")}',
            $page->getContent(),
        );

        foreach (['1x', '2x', 'attr', 'block'] as $name) {
            $this->get($prefix.'img/'.$name.'.png')->assertOk();
        }
    }

    /**
     * Saving work and publishing it are separate actions: editing must never
     * change what visitors see.
     */
    public function test_saving_a_revision_does_not_change_the_published_site(): void
    {
        $user = User::factory()->create();
        $project = $this->makeProject($user, 'Portofolio', 'portofolio');
        $service = app(SiteDeploymentService::class);
        $first = $service->deployUpload($project, $user, $this->htmlUpload('<h1>Versi satu</h1>'));
        $file = $first->files->firstWhere('path', 'index.html');
        $this->publishWorking($project, $user);

        $this->get('/s/portofolio/')->assertOk()->assertSee('Versi satu');

        $this->actingAs($user)
            ->put(route('files.update', [$project, $file]), [
                'content' => '<h1>Versi dua</h1>',
                'base_version' => $project->fresh()->lock_version,
            ])
            ->assertRedirect();

        $project->refresh();
        $this->assertNotSame($first->id, $project->working_deployment_id);

        // Working copy advanced; the public site is untouched.
        $this->get('/s/portofolio/')->assertOk()->assertSee('Versi satu')->assertDontSee('Versi dua');
        $this->assertStringContainsString(
            'Versi satu',
            File::get($service->directory($project, $first).DIRECTORY_SEPARATOR.'index.html'),
        );

        $this->actingAs($user)
            ->post(route('deployments.publish', [$project, $project->workingDeployment]), [
                'base_version' => $project->lock_version,
            ])
            ->assertRedirect();

        $this->get('/s/portofolio/')->assertOk()->assertSee('Versi dua');
    }

    /**
     * Restoring an old snapshot returns it to the working space and leaves the
     * published release alone until it is published deliberately.
     */
    public function test_restoring_a_snapshot_does_not_publish_it(): void
    {
        $user = User::factory()->create();
        $project = $this->makeProject($user, 'Pulih', 'pulih');
        $service = app(SiteDeploymentService::class);
        $first = $service->deployUpload($project, $user, $this->htmlUpload('<h1>Versi satu</h1>'));
        $this->publishWorking($project, $user);
        $second = $service->deployUpload($project, $user, $this->htmlUpload('<h1>Versi dua</h1>'));
        $this->publishWorking($project, $user);

        $this->get('/s/pulih/')->assertOk()->assertSee('Versi dua');

        $this->actingAs($user)
            ->post(route('deployments.restore', [$project, $first]), [
                'base_version' => $project->fresh()->lock_version,
            ])
            ->assertRedirect();

        $project->refresh();
        $this->assertNotSame($second->id, $project->working_deployment_id);
        $this->assertSame(
            '<h1>Versi satu</h1>',
            File::get(app(SiteDeploymentService::class)->directory($project, $project->workingDeployment).'/index.html'),
        );

        // Public serving still reflects the last published release.
        $this->get('/s/pulih/')->assertOk()->assertSee('Versi dua')->assertDontSee('Versi satu');
    }

    public function test_unpublishing_stops_public_serving_without_deleting_files(): void
    {
        $user = User::factory()->create();
        $project = $this->makeProject($user, 'Nonaktif', 'nonaktif');
        $deployment = app(SiteDeploymentService::class)->deployUpload($project, $user, $this->htmlUpload('<h1>Ada</h1>'));
        $this->publishWorking($project, $user);
        $this->get('/s/nonaktif/')->assertOk();

        $this->actingAs($user)
            ->post(route('deployments.unpublish', $project), ['base_version' => $project->fresh()->lock_version])
            ->assertRedirect();

        $this->get('/s/nonaktif/')->assertNotFound();
        $this->assertDirectoryExists(app(SiteDeploymentService::class)->directory($project->fresh(), $deployment));
    }

    public function test_a_stale_base_version_is_rejected_without_touching_the_project(): void
    {
        $user = User::factory()->create();
        $project = $this->makeProject($user, 'Konflik', 'konflik');
        $service = app(SiteDeploymentService::class);
        $service->deployUpload($project, $user, $this->htmlUpload('<h1>Asli</h1>'));
        $stale = $project->fresh()->lock_version;
        $service->deployUpload($project, $user, $this->htmlUpload('<h1>Pekerjaan lain</h1>'));

        $this->actingAs($user)
            ->postJson(route('files.store', $project), [
                'path' => 'catatan.txt',
                'content' => 'baru',
                'base_version' => $stale,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('base_version');

        $this->assertDatabaseMissing('deployment_files', ['path' => 'catatan.txt']);
    }

    public function test_other_users_cannot_manage_a_project(): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();
        $project = $this->makeProject($owner, 'Milik Pemilik', 'milik-pemilik');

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
        $project = $this->makeProject($user, 'Preview', 'preview');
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

        $this->publishWorking($project, $user);
        $public = $this->get('/s/preview/docs/')->assertOk();
        $assetPrefix = $this->assetPrefix($public->getContent());
        $this->assertStringContainsString('<base href="'.$assetPrefix.'docs/">', $public->getContent());
        $this->get($assetPrefix.'pixel.svg')->assertOk();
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

        $this->publishWorking(Project::where('slug', 'windows-export')->firstOrFail(), $user);
        $this->get('/s/windows-export/assets/style.css')->assertOk();
    }

    public function test_deep_wrapped_htm_index_preserves_an_existing_relative_base(): void
    {
        $user = User::factory()->create();
        $project = $this->makeProject($user, 'Export', 'export');
        app(SiteDeploymentService::class)->deployUpload($project, $user, $this->zipUpload([
            'export/dist/INDEX.HTM' => '<!doctype html><html><head><base href="./assets/"></head><body><img src="pixel.svg"></body></html>',
            'export/dist/assets/pixel.svg' => '<svg xmlns="http://www.w3.org/2000/svg"/>',
            'export/dist/docs/page.html' => '<a href="#section">Jump</a><h1 id="section">Section</h1>',
        ]));

        $this->publishWorking($project, $user);
        $root = $this->get('/s/export')->assertOk();
        $rootPrefix = $this->assetPrefix($root->getContent());
        $this->assertStringContainsString('href="'.$rootPrefix.'./assets/"', $root->getContent());
        $this->get($rootPrefix.'assets/pixel.svg')->assertOk();

        $nested = $this->get('/s/export/docs/page.html')->assertOk();
        $this->assertStringContainsString(
            '<base href="'.$rootPrefix.'docs/page.html">',
            $nested->getContent(),
        );
    }

    public function test_preview_capabilities_expire_reject_tampering_and_pin_the_deployment(): void
    {
        $user = User::factory()->create();
        $project = $this->makeProject($user, 'Draft', 'draft');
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
        $project = $this->makeProject($user, 'Mine', 'mine');
        $otherProject = $this->makeProject($otherUser, 'Other', 'other');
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
        $this->publishWorking($otherProject, $otherUser);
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

        $this->publishWorking($project, $user);
        $this->get('/s/html-fragment')->assertOk()->assertSee('Revised fragment');
    }

    public function test_binary_or_invalid_utf8_text_files_cannot_break_or_enter_the_editor(): void
    {
        $user = User::factory()->create();
        $project = $this->makeProject($user, 'Binary', 'binary');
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
        $project = $this->makeProject($user, 'Editor', 'editor');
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
            $file = $project->workingDeployment->files->firstWhere('path', 'notes.txt');
            $this->assertSame($content, File::get($service->directory($project, $project->workingDeployment).DIRECTORY_SEPARATOR.'notes.txt'));
        }

        $this->putJson(route('files.update', [$project, $file]), [])->assertUnprocessable()
            ->assertJsonValidationErrors('content');
    }

    public function test_service_rejects_uploads_above_the_upload_size_limit(): void
    {
        $user = User::factory()->create();
        $project = $this->makeProject($user, 'Large', 'large');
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
        $project = $this->makeProject($owner, 'Cadangan', 'cadangan');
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
        $this->assertSame($current->id, $project->fresh()->working_deployment_id);
        $this->get('/s/cadangan')->assertNotFound();
    }

    public function test_download_rejects_guests_other_owners_and_mismatched_projects(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $project = $this->makeProject($owner, 'Privat', 'privat');
        $otherProject = $this->makeProject($other, 'Lain', 'lain');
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
        $project = $this->makeProject($owner, 'Tidak lengkap', 'tidak-lengkap');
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
        $project = $this->makeProject($owner, 'Bandingkan', 'bandingkan');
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

        $this->actingAs($owner)->get(route('deployments.compare', [$project, $second]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('projects/compare')
            ->where('baseId', $first->id)->where('targetId', $second->id)
            ->where('summary', ['added' => 1, 'modified' => 1, 'removed' => 1, 'unchanged' => 1])
            ->where('changes.0.path', '0123')
            ->where('changes.0.status', 'removed')
            ->where('changes.0.beforeSize', 3)
            ->where('changes.0.afterSize', null)
            ->where('changes.1.path', '123')
            ->where('changes.1.status', 'added')
            ->where('changes.1.beforeSize', null)
            ->where('changes.1.afterSize', 0)
            ->where('changes.2.path', 'assets/image.bin')
            ->where('changes.2.status', 'modified')
            ->where('changes.2.beforeSize', 2)
            ->where('changes.2.afterSize', 2));

        $this->get(route('deployments.compare', ['project' => $project, 'deployment' => $first, 'base' => $second->id]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('changes.0.path', '0123')
            ->where('changes.0.status', 'added')
            ->where('changes.1.path', '123')
            ->where('changes.1.status', 'removed')
            ->where('changes.2.path', 'assets/image.bin')
            ->where('changes.2.status', 'modified'));

        $this->get(route('deployments.compare', ['project' => $project, 'deployment' => $first, 'base' => $first->id]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('changes', [])->where('summary', ['added' => 0, 'modified' => 0, 'removed' => 0, 'unchanged' => 3]));
        // Comparison never moves the working or published pointer.
        $this->assertSame($second->id, $project->fresh()->working_deployment_id);
        $this->assertNull($project->fresh()->published_release_id);
        $this->get('/s/bandingkan')->assertNotFound();
    }

    public function test_comparison_does_not_expose_other_projects_or_owners(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Satu', 'satu');
        $otherProject = $this->makeProject($owner, 'Dua', 'dua');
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

    public function test_file_operations_preserve_history_whitespace_and_binary_bytes(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'File', 'file');
        $service = app(SiteDeploymentService::class);
        $first = $service->deployUpload($project, $owner, $this->zipUpload([
            'index.html' => '<h1>Home</h1>', 'assets/pixel.bin' => "\x00\xff\x01",
        ]));
        $content = "  body { color: blue; }\n\t";
        $this->actingAs($owner)->post(route('files.store', $project), [
            'base_version' => $this->version($project), 'path' => 'assets/site.css', 'content' => $content,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $second = $project->fresh()->workingDeployment;
        $this->assertNotSame($first->id, $second->id);
        $this->publishWorking($project, $owner);
        $this->get('/s/file/assets/site.css')->assertOk()->assertContent($content);
        $this->assertFileDoesNotExist($service->directory($project, $first).'/assets/site.css');

        $binary = $second->files->firstWhere('path', 'assets/pixel.bin');
        $this->patch(route('files.rename', [$project, $binary]), [
            'base_version' => $this->version($project), 'path' => 'images/pixel.bin',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $third = $project->fresh()->workingDeployment;
        $this->publishWorking($project, $owner);
        $this->assertSame("\x00\xff\x01", File::get($service->directory($project, $third).'/images/pixel.bin'));
        $this->get('/s/file/assets/pixel.bin')->assertNotFound();
        $this->assertSame("\x00\xff\x01", File::get($service->directory($project, $second).'/assets/pixel.bin'));

        $this->delete(route('files.destroy', [$project, $third->files->firstWhere('path', 'images/pixel.bin')]), [
            'base_version' => $this->version($project),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->publishWorking($project, $owner);
        $this->get('/s/file/images/pixel.bin')->assertNotFound();
        $this->post(route('deployments.restore', [$project, $third]), [
            'base_version' => $this->version($project),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('deployments.publish', [$project, $project->fresh()->workingDeployment]), [
            'base_version' => $this->version($project),
        ])->assertRedirect();
        $this->get('/s/file/images/pixel.bin')->assertOk();
        $this->assertSame([], File::directories(storage_path('app/private/staging')));
    }

    public function test_file_operations_reject_stale_revision_and_removal_of_last_root_index(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Safe', 'safe');
        $service = app(SiteDeploymentService::class);
        $first = $service->deployUpload($project, $owner, $this->htmlUpload('<h1>Home</h1>'));
        $index = $first->files->first();
        $this->actingAs($owner)->delete(route('files.destroy', [$project, $index]), ['base_version' => $this->version($project)])
            ->assertSessionHasErrors('path');
        $this->patch(route('files.rename', [$project, $index]), ['base_version' => $this->version($project), 'path' => 'nested/index.html'])
            ->assertSessionHasErrors('path');
        $this->assertSame($first->id, $project->fresh()->working_deployment_id);
        $this->assertSame(1, $project->deployments()->count());

        // Capture the version this tab saw, then let another action advance it.
        $staleVersion = $this->version($project);
        $this->post(route('files.store', $project), ['base_version' => $staleVersion, 'path' => 'index.htm', 'content' => ''])
            ->assertSessionHasNoErrors();
        $second = $project->fresh()->workingDeployment;
        $this->post(route('files.store', $project), ['base_version' => $staleVersion, 'path' => 'stale.txt', 'content' => ''])
            ->assertSessionHasErrors('base_version');
        $this->delete(route('files.destroy', [$project, $index]), ['base_version' => $staleVersion])
            ->assertSessionHasErrors('base_version');
        $this->assertDatabaseMissing('deployment_files', ['path' => 'stale.txt']);
        $this->delete(route('files.destroy', [$project, $second->files->firstWhere('path', 'index.html')]), ['base_version' => $this->version($project)])
            ->assertSessionHasNoErrors();
        $current = $project->fresh()->workingDeployment;
        $this->assertSame(['index.htm'], $current->files->pluck('path')->all());
        $this->assertSame('', File::get($service->directory($project, $current).'/index.htm'));
        $this->assertSame([], File::directories(storage_path('app/private/staging')));
    }

    #[DataProvider('invalidManagedPaths')]
    public function test_managed_paths_cannot_escape_or_overwrite(string $path): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Paths', 'paths');
        $first = app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->zipUpload([
            'index.html' => '<h1>Home</h1>', 'folder.txt/file.txt' => 'kept',
        ]));
        $this->actingAs($owner)->post(route('files.store', $project), [
            'base_version' => $this->version($project), 'path' => $path, 'content' => 'overwrite',
        ])->assertSessionHasErrors('path');
        $this->patch(route('files.rename', [$project, $first->files->firstWhere('path', 'index.html')]), [
            'base_version' => $this->version($project), 'path' => $path,
        ])->assertSessionHasErrors('path');
        $this->assertSame($first->id, $project->fresh()->working_deployment_id);
        $this->assertSame(1, $project->deployments()->count());
    }

    public static function invalidManagedPaths(): array
    {
        return array_map(fn ($path) => [$path], [
            '../outside.txt', '/absolute.txt', 'CON.txt', 'file.txt:stream', 'folder./bad.txt',
            'INDEX.HTML', 'index.html/child.txt', 'folder.txt', 'Folder.txt/other.txt', 'index.html',
        ]);
    }

    public function test_file_management_is_owner_only_and_rejects_foreign_files_and_invalid_text(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $project = $this->makeProject($owner, 'Owner', 'owner');
        $otherProject = $this->makeProject($other, 'Other', 'other');
        $service = app(SiteDeploymentService::class);
        $base = $service->deployUpload($project, $owner, $this->htmlUpload('<h1>Owner</h1>'));
        $foreign = $service->deployUpload($otherProject, $other, $this->htmlUpload('<h1>Other</h1>'))->files->first();
        $payload = ['base_version' => $this->version($project), 'path' => 'new.txt', 'content' => ''];
        $this->post(route('files.store', $project), $payload)->assertRedirect(route('login'));
        $this->actingAs($other)->post(route('files.store', $project), $payload)->assertForbidden();
        $this->actingAs($owner)->patch(route('files.rename', [$project, $foreign]), $payload)->assertNotFound();
        $this->delete(route('files.destroy', [$project, $foreign]), $payload)->assertNotFound();
        foreach (["\x00binary", str_repeat('x', SiteDeploymentService::MAX_EDIT_BYTES + 1)] as $content) {
            $this->post(route('files.store', $project), array_replace($payload, ['content' => $content]))->assertSessionHasErrors('content');
        }
        $this->post(route('files.store', $project), array_replace($payload, ['path' => 'shell.php']))->assertSessionHasErrors('path');
        $this->assertSame(1, $project->deployments()->count());
    }

    public function test_deleted_folder_can_be_reused_as_a_file_path(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Reuse', 'reuse');
        $base = app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->zipUpload([
            'index.html' => '<h1>Home</h1>', 'notes.txt/old.txt' => 'old',
        ]));
        $this->actingAs($owner)->delete(route('files.destroy', [$project, $base->files->firstWhere('path', 'notes.txt/old.txt')]), [
            'base_version' => $this->version($project),
        ])->assertSessionHasNoErrors();
        $this->post(route('files.store', $project), [
            'base_version' => $this->version($project), 'path' => 'notes.txt', 'content' => 'new',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('new', File::get(app(SiteDeploymentService::class)->directory($project, $project->fresh()->workingDeployment).'/notes.txt'));
    }

    private function htmlUpload(string $contents): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'luncur-html-');
        file_put_contents($path, $contents);
        $this->temporaryFiles[] = $path;

        return new UploadedFile($path, 'index.html', 'text/html', UPLOAD_ERR_OK, true);
    }

    /** @param array<string, string> $files */
    private function makeProject(User $owner, string $name, string $slug): Project
    {
        return app(ProjectService::class)->create($owner, $name, $slug);
    }

    /**
     * Publish the current working snapshot so /s/{slug} serves it.
     */
    private function publishWorking(Project $project, User $actor): Release
    {
        $project->refresh();

        return app(ProjectReleaseService::class)->publish(
            project: $project,
            actor: $actor,
            deployment: $project->workingDeployment,
            configuration: ['routing' => 'static', 'not_found' => null],
            expectedVersion: $project->lock_version,
        );
    }

    private function version(Project $project): int
    {
        return $project->fresh()->lock_version;
    }

    /**
     * Extract the versioned asset prefix the server injected into a document.
     */
    private function assetPrefix(string $html): string
    {
        if (preg_match('#<base href="([^"]+)"#', $html, $matches) !== 1) {
            $this->fail('The served document has no base href.');
        }

        // Documents may append a directory or an author-supplied base; the
        // pinned prefix is always the leading /v/{project}/{deployment}/.
        if (preg_match('#^(/v/[^/]+/[^/]+/)#', $matches[1], $prefix) !== 1) {
            $this->fail('The served document is not pinned to a deployment prefix.');
        }

        return $prefix[1];
    }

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
