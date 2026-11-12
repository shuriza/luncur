<?php

namespace Database\Seeders;

use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\User;
use App\Services\ContentDisk;
use App\Services\ProjectMembershipService;
use App\Services\ProjectReleaseService;
use App\Services\ProjectService;
use App\Services\ReleaseApprovalService;
use App\Services\SiteDeploymentService;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Throwable;
use ZipArchive;

class DemoSeeder extends Seeder
{
    public const PASSWORD = 'LuncurDemo2026!';

    public const OWNER_EMAIL = 'owner@demo.luncur.test';

    public const EDITOR_EMAIL = 'editor@demo.luncur.test';

    public const VIEWER_EMAIL = 'viewer@demo.luncur.test';

    public function run(
        ProjectService $projects,
        SiteDeploymentService $deployments,
        ProjectReleaseService $releases,
        ReleaseApprovalService $approvals,
        ProjectMembershipService $memberships,
    ): void {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('DemoSeeder hanya boleh dijalankan di lingkungan local/testing, bukan produksi.');
        }

        if (DB::connection()->getDriverName() !== 'sqlite' || ContentDisk::name() !== 'local') {
            throw new RuntimeException('DemoSeeder memerlukan SQLite dan content disk local pada checkout demo terpisah.');
        }

        if (User::query()->exists() || Project::withTrashed()->exists()) {
            throw new RuntimeException('DemoSeeder menolak database yang sudah berisi akun/proyek. Gunakan checkout demo dengan database kosong.');
        }

        $published = File::get(resource_path('demo/published.html'));
        $draft = File::get(resource_path('demo/draft.html'));
        $styles = File::get(resource_path('demo/styles.css'));
        $notFound = File::get(resource_path('demo/404.html'));
        $configuration = ['routing' => 'static', 'not_found' => '404.html', 'redirects' => []];
        /** @var list<Project> $createdProjects */
        $createdProjects = [];

        try {
            DB::transaction(function () use ($projects, $deployments, $releases, $approvals, $memberships, $published, $draft, $styles, $notFound, $configuration, &$createdProjects): void {
                $owner = $this->account('Pemilik Demo', self::OWNER_EMAIL, 'studio');
                $editor = $this->account('Editor Demo', self::EDITOR_EMAIL);
                $viewer = $this->account('Viewer Demo', self::VIEWER_EMAIL);

                foreach ([
                    ['Ruang Reka — publik dan draft', 'demo-ruang-reka'],
                    ['Ruang Reka — tinjauan rilis', 'demo-tinjauan'],
                    ['Ruang Reka — draft baru', 'demo-draft'],
                ] as [$name, $slug]) {
                    $project = $projects->create($owner, $name, $slug, $configuration);
                    $createdProjects[] = $project;

                    foreach ([[$editor, ProjectMember::ROLE_EDITOR], [$viewer, ProjectMember::ROLE_VIEWER]] as [$member, $role]) {
                        $invitation = $memberships->invite($project, $owner, $member->email, $role);
                        $memberships->accept($member, $invitation['token']);
                    }

                    $upload = $this->archive([
                        'index.html' => $slug === 'demo-tinjauan' ? $draft : $published,
                        'styles.css' => $styles,
                        '404.html' => $notFound,
                    ]);

                    try {
                        $deployment = $deployments->deployUpload(
                            $project,
                            $owner,
                            $upload,
                            $project->lock_version,
                            'Unggahan awal demonstrasi Luncur.',
                        );
                    } finally {
                        File::delete($upload->getPathname());
                    }

                    $project->refresh();
                    if ($slug === 'demo-ruang-reka') {
                        $releases->publish($project, $owner, $deployment, $configuration, $project->lock_version, 'Versi awal yang dilihat pengunjung.');
                        $project->refresh();
                        $deployments->editFiles($project, $editor, $project->lock_version, ['index.html' => $draft]);
                    } elseif ($slug === 'demo-tinjauan') {
                        $project->forceFill(['requires_release_approval' => true])->save();
                        $approvals->request($project, $editor, $deployment, $configuration, 'Mohon tinjau informasi lokakarya sebelum diterbitkan.');
                    }
                }
            });
        } catch (Throwable $exception) {
            // Database rollback cannot remove filesystem snapshots created by uploads.
            foreach ($createdProjects as $project) {
                $deployments->deleteProjectFiles($project);
            }

            throw $exception;
        }

        $this->command->info('Demo siap: tiga proyek dan akun pemilik/editor/viewer. Data ini hanya untuk demo lokal.');
        $this->command->table(['Peran', 'Email', 'Kata sandi'], [
            ['Pemilik (Studio)', self::OWNER_EMAIL, self::PASSWORD],
            ['Editor', self::EDITOR_EMAIL, self::PASSWORD],
            ['Viewer', self::VIEWER_EMAIL, self::PASSWORD],
        ]);
        foreach ($createdProjects as $project) {
            $this->command->line($project->name.': '.route('projects.show', $project));
        }
        $this->command->line('Publik: '.$createdProjects[0]->publicUrl());
    }

    private function account(string $name, string $email, string $plan = 'starter'): User
    {
        $user = new User;
        $user->forceFill([
            'name' => $name,
            'email' => $email,
            'email_verified_at' => now(),
            'password' => self::PASSWORD,
            'plan' => $plan,
        ])->save();

        return $user;
    }

    /** @param array<string, string> $files */
    private function archive(array $files): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'luncur-demo-');
        if ($path === false) {
            throw new RuntimeException('Arsip demo tidak dapat dibuat.');
        }

        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            File::delete($path);
            throw new RuntimeException('Arsip demo tidak dapat dibuka.');
        }

        try {
            foreach ($files as $name => $contents) {
                if (! $zip->addFromString($name, $contents)) {
                    throw new RuntimeException('File demo tidak dapat dimasukkan ke arsip.');
                }
            }
        } catch (Throwable $exception) {
            $zip->close();
            File::delete($path);
            throw $exception;
        }

        if (! $zip->close()) {
            File::delete($path);
            throw new RuntimeException('Arsip demo tidak dapat diselesaikan.');
        }

        return new UploadedFile($path, 'ruang-reka-demo.zip', 'application/zip', UPLOAD_ERR_OK, true);
    }
}
