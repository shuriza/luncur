<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\DeploymentDiffService;
use App\Services\ProjectService;
use App\Services\SiteDeploymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;
use ZipArchive;

/**
 * The line diff must stay bounded, must not execute untrusted content, and must
 * fall back to a summary for anything it cannot compare safely.
 */
class DeploymentDiffTest extends TestCase
{
    use RefreshDatabase;

    private string $testStoragePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->testStoragePath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'luncur-diff-'.bin2hex(random_bytes(12));
        File::ensureDirectoryExists($this->testStoragePath);
        $this->app->useStoragePath($this->testStoragePath);
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->testStoragePath);

        parent::tearDown();
    }

    private function zipUpload(array $files): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'luncur-diff-zip-');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach ($files as $name => $contents) {
            $zip->addFromString($name, $contents);
        }

        $zip->close();

        return new UploadedFile($path, 'site.zip', 'application/zip', UPLOAD_ERR_OK, true);
    }

    private function htmlUpload(string $contents): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'luncur-diff-html-');
        file_put_contents($path, $contents);

        return new UploadedFile($path, 'index.html', 'text/html', UPLOAD_ERR_OK, true);
    }

    public function test_a_modified_text_file_produces_a_line_diff(): void
    {
        $owner = User::factory()->create();
        $project = app(ProjectService::class)->create($owner, 'Diff', 'diff');
        $service = app(SiteDeploymentService::class);

        $first = $service->deployUpload($project, $owner, $this->zipUpload([
            'index.html' => "<h1>Home</h1>\n",
            'catatan.txt' => "satu\ndua\ntiga\n",
        ]));

        $second = $service->deployUpload($project, $owner, $this->zipUpload([
            'index.html' => "<h1>Home</h1>\n",
            'catatan.txt' => "satu\ndua berubah\ntiga\nempat\n",
        ]));

        $diff = app(DeploymentDiffService::class)->diff($project, $first, $second, 'catatan.txt');

        $this->assertSame('modified', $diff['status']);
        $this->assertSame('text', $diff['mode']);
        $this->assertContains('removed', array_column($diff['lines'], 'type'));
        $this->assertContains('added', array_column($diff['lines'], 'type'));

        $removed = array_values(array_filter($diff['lines'], fn ($line) => $line['type'] === 'removed'));
        $added = array_values(array_filter($diff['lines'], fn ($line) => $line['type'] === 'added'));
        $this->assertSame('dua', $removed[0]['text']);
        $this->assertSame('dua berubah', $added[0]['text']);
        $this->assertSame('empat', $added[1]['text']);
    }

    public function test_a_binary_file_falls_back_to_a_summary(): void
    {
        $owner = User::factory()->create();
        $project = app(ProjectService::class)->create($owner, 'Biner', 'biner');
        $service = app(SiteDeploymentService::class);

        $first = $service->deployUpload($project, $owner, $this->zipUpload([
            'index.html' => '<h1>Home</h1>',
            'gambar.bin' => "\x00\x01\x02",
        ]));

        $second = $service->deployUpload($project, $owner, $this->zipUpload([
            'index.html' => '<h1>Home</h1>',
            'gambar.bin' => "\x00\x01\x03",
        ]));

        $diff = app(DeploymentDiffService::class)->diff($project, $first, $second, 'gambar.bin');

        $this->assertSame('modified', $diff['status']);
        $this->assertSame('summary', $diff['mode']);
        $this->assertNotNull($diff['reason']);
        $this->assertSame([], $diff['lines']);
    }

    public function test_an_unchanged_file_reports_no_difference(): void
    {
        $owner = User::factory()->create();
        $project = app(ProjectService::class)->create($owner, 'Sama', 'sama');
        $service = app(SiteDeploymentService::class);

        $first = $service->deployUpload($project, $owner, $this->htmlUpload("<h1>Home</h1>\n"));
        $second = $service->deployUpload($project, $owner, $this->htmlUpload("<h1>Home</h1>\n"));

        $diff = app(DeploymentDiffService::class)->diff($project, $first, $second, 'index.html');

        $this->assertSame('unchanged', $diff['status']);
        $this->assertSame('summary', $diff['mode']);
    }

    /**
     * The page must render untrusted content as text. A script tag inside the
     * diffed file is data, not markup.
     */
    public function test_the_diff_page_never_renders_untrusted_markup(): void
    {
        $owner = User::factory()->create();
        $project = app(ProjectService::class)->create($owner, 'Aman', 'aman');
        $service = app(SiteDeploymentService::class);

        $first = $service->deployUpload($project, $owner, $this->zipUpload([
            'index.html' => '<h1>Home</h1>',
            'x.txt' => "aman\n",
        ]));

        $second = $service->deployUpload($project, $owner, $this->zipUpload([
            'index.html' => '<h1>Home</h1>',
            'x.txt' => "<script>alert('xss')</script>\n",
        ]));

        $this->actingAs($owner)
            ->get(route('deployments.diff', [$project, $second]).'?base='.$first->id.'&path=x.txt')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('projects/diff')
                ->where('diff.mode', 'text'));
    }

    public function test_the_diff_endpoint_is_owner_only_and_project_scoped(): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();
        $project = app(ProjectService::class)->create($owner, 'Satu', 'satu');
        $other = app(ProjectService::class)->create($owner, 'Dua', 'dua');
        $service = app(SiteDeploymentService::class);

        $first = $service->deployUpload($project, $owner, $this->htmlUpload('<h1>A</h1>'));
        $second = $service->deployUpload($project, $owner, $this->htmlUpload('<h1>B</h1>'));
        $foreign = $service->deployUpload($other, $owner, $this->htmlUpload('<h1>C</h1>'));

        $url = route('deployments.diff', [$project, $second]).'?base='.$first->id.'&path=index.html';

        $this->get($url)->assertRedirect(route('login'));
        $this->actingAs($intruder)->get($url)->assertForbidden();
        $this->actingAs($owner)->get($url)->assertOk();

        // A base deployment from another project must not resolve.
        $this->actingAs($owner)
            ->get(route('deployments.diff', [$project, $second]).'?base='.$foreign->id.'&path=index.html')
            ->assertNotFound();
    }

    public function test_a_missing_path_is_a_validation_error(): void
    {
        $owner = User::factory()->create();
        $project = app(ProjectService::class)->create($owner, 'Kosong', 'kosong');
        $service = app(SiteDeploymentService::class);
        $first = $service->deployUpload($project, $owner, $this->htmlUpload('<h1>A</h1>'));
        $second = $service->deployUpload($project, $owner, $this->htmlUpload('<h1>B</h1>'));

        $this->actingAs($owner)
            ->get(route('deployments.diff', [$project, $second]).'?base='.$first->id)
            ->assertSessionHasErrors('path');
    }
}
