<?php

namespace App\Services;

use App\Models\Deployment;
use App\Support\DeploymentRules;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;

/**
 * Plans and applies file-set mutations.
 *
 * Every file operation — create, edit, rename, delete, batch — is validated
 * against the file set that would result, before anything is written. That is
 * what makes a batch atomic: one bad entry cannot leave a half-applied
 * revision behind, because the whole plan is rejected first.
 *
 * The collision rules are the subtle part. Two names that differ only in case
 * are one file on a case-insensitive filesystem, so a target that matches an
 * existing path case-insensitively but not exactly is a collision, not a
 * replacement.
 */
class DeploymentFilePlanner
{
    /**
     * Validate a whole batch and return the operations to apply.
     *
     * @param  list<array{type: string, path: string, target?: string|null, content?: string|null}>  $operations
     * @return list<array{type: string, from: string|null, target: string, content: string|null}>
     */
    public function plan(Deployment $base, array $operations): array
    {
        $existing = [];
        foreach ($base->files as $file) {
            $existing[mb_strtolower($file->path, 'UTF-8')] = $file->path;
        }

        $planned = [];
        $current = $existing;

        foreach ($operations as $index => $operation) {
            $type = $operation['type'];
            if (! in_array($type, ['create', 'rename', 'delete', 'edit'], true)) {
                throw ValidationException::withMessages(['operations' => 'Operasi ke-'.($index + 1).' tidak dikenal.']);
            }

            // No trimming: an absolute path must be rejected, not silently fixed.
            $path = str_replace('\\', '/', $operation['path']);
            $this->assertSafeRelativePath($path);

            $key = mb_strtolower($path, 'UTF-8');

            if ($type === 'create') {
                if (isset($current[$key])) {
                    throw ValidationException::withMessages(['path' => 'Path sudah ada atau berbenturan dengan nama file/folder.']);
                }

                $target = str_replace('\\', '/', (string) ($operation['target'] ?? $path));
                $this->assertSafeRelativePath($target);
                $this->assertNoPathConflict($current, $target, null);

                $content = (string) ($operation['content'] ?? '');
                $this->assertEditableContent($target, $content);
                $current[mb_strtolower($target, 'UTF-8')] = $target;
                $planned[] = ['type' => 'create', 'from' => null, 'target' => $target, 'content' => $content];

                continue;
            }

            if (! isset($current[$key])) {
                throw ValidationException::withMessages(['path' => "File {$path} tidak ditemukan pada revisi kerja."]);
            }
            $sourcePath = $current[$key];

            if ($type === 'delete') {
                unset($current[$key]);
                $planned[] = ['type' => 'delete', 'from' => $sourcePath, 'target' => $sourcePath, 'content' => null];

                continue;
            }

            if ($type === 'edit') {
                $content = (string) ($operation['content'] ?? '');
                $this->assertEditableContent($sourcePath, $content);
                $planned[] = ['type' => 'edit', 'from' => $sourcePath, 'target' => $sourcePath, 'content' => $content];

                continue;
            }

            $target = str_replace('\\', '/', (string) ($operation['target'] ?? ''));
            $this->assertSafeRelativePath($target);

            // A rename that does not actually change the path is a no-op that
            // would silently succeed on case-insensitive filesystems.
            if (mb_strtolower($target, 'UTF-8') === $key) {
                throw ValidationException::withMessages(['path' => 'Path sudah ada atau berbenturan dengan nama file/folder.']);
            }

            $this->assertNoPathConflict($current, $target, $sourcePath);

            unset($current[$key]);
            $current[mb_strtolower($target, 'UTF-8')] = $target;
            $planned[] = ['type' => 'rename', 'from' => $sourcePath, 'target' => $target, 'content' => null];
        }

        $paths = array_map(static fn (string $value): string => mb_strtolower($value, 'UTF-8'), array_values($current));
        if (! in_array('index.html', $paths, true) && ! in_array('index.htm', $paths, true)) {
            throw ValidationException::withMessages([
                'path' => 'Revisi harus tetap memiliki index.html atau index.htm di root.',
            ]);
        }

        return $planned;
    }

    /**
     * Write a validated plan into a staging copy of the site.
     *
     * @param  list<array{type: string, from: string|null, target: string, content: string|null}>  $planned
     */
    public function apply(string $staging, array $planned): void
    {
        foreach ($planned as $entry) {
            if ($entry['type'] === 'delete') {
                $absolute = $this->safeAbsolutePath($staging, $entry['target']);
                abort_unless(File::isFile($absolute), 404);
                if (! File::delete($absolute)) {
                    throw ValidationException::withMessages(['path' => 'File tidak dapat dihapus.']);
                }
                $this->pruneEmptyParents($staging, dirname($absolute));

                continue;
            }

            $target = $this->safeAbsolutePath($staging, $entry['target']);
            File::ensureDirectoryExists(dirname($target));

            if ($entry['type'] === 'rename') {
                $origin = $this->safeAbsolutePath($staging, (string) $entry['from']);
                abort_unless(File::isFile($origin), 404);
                if (! File::move($origin, $target)) {
                    throw ValidationException::withMessages(['path' => 'File tidak dapat dipindahkan.']);
                }
                $this->pruneEmptyParents($staging, dirname($origin));

                continue;
            }

            $content = (string) $entry['content'];
            if (File::put($target, $content) !== strlen($content)) {
                throw ValidationException::withMessages(['content' => 'File tidak dapat disimpan.']);
            }
        }
    }

    /**
     * Reject a target that collides with a different existing path.
     *
     * An exact-case match on `$allowSelf` is a replacement of that same file and
     * is allowed; anything that only matches case-insensitively is a collision,
     * because the two names would be one file on a case-insensitive filesystem.
     *
     * @param  array<string, string>  $current  lowercased path => canonical path
     * @param  string  $field  the caller's form field, so the refusal lands on a field that is rendered
     */
    public function assertNoPathConflict(array $current, string $target, ?string $allowSelf, string $field = 'path'): void
    {
        $segments = explode('/', $target);

        foreach ($current as $canonical) {
            if ($canonical === $allowSelf) {
                continue;
            }

            $parts = explode('/', $canonical);
            foreach ($segments as $index => $segment) {
                if (! isset($parts[$index]) || mb_strtolower($segment, 'UTF-8') !== mb_strtolower($parts[$index], 'UTF-8')) {
                    break;
                }

                if ($segment !== $parts[$index] || $index === count($segments) - 1 || $index === count($parts) - 1) {
                    throw ValidationException::withMessages([$field => 'Path sudah ada atau berbenturan dengan nama file/folder.']);
                }
            }
        }
    }

    public function assertEditableContent(string $path, string $content): void
    {
        if (! DeploymentRules::isEditableExtension($path)) {
            throw ValidationException::withMessages([
                'path' => 'Gunakan ekstensi file teks: HTML, CSS, JS, JSON, SVG, XML, TXT, atau MD.',
            ]);
        }

        if (strlen($content) > DeploymentRules::MAX_EDIT_BYTES || ! DeploymentRules::isText($content)) {
            throw ValidationException::withMessages([
                'content' => 'Isi file harus berupa teks UTF-8 dengan ukuran maksimal 2 MB.',
            ]);
        }
    }

    /**
     * Report a whole-revision failure against the field the caller's form owns.
     *
     * The upload path is the only one that naturally reports on `upload`, but
     * the form that triggered it is a file form, a batch form, or the editor.
     * Leaving the message on a field nothing renders made the refusal look like
     * a button that did nothing.
     *
     * @param  array<string, list<string>>  $errors
     * @return array<string, list<string>>
     */
    public function remapErrors(array $errors, string $field): array
    {
        if (isset($errors['upload']) && ! isset($errors[$field])) {
            $errors[$field] = $errors['upload'];
            unset($errors['upload']);
        }

        return $errors;
    }

    private function assertSafeRelativePath(string $path): void
    {
        app(DeploymentArchiveService::class)->assertSafeRelativePath($path);
    }

    private function safeAbsolutePath(string $root, string $relative): string
    {
        return app(DeploymentArchiveService::class)->safeAbsolutePath($root, $relative);
    }

    private function pruneEmptyParents(string $root, string $directory): void
    {
        while ($directory !== $root && File::isDirectory($directory) && File::isEmptyDirectory($directory)) {
            File::deleteDirectory($directory);
            $directory = dirname($directory);
        }
    }
}
