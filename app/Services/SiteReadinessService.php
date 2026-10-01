<?php

namespace App\Services;

use App\Models\Deployment;
use App\Models\DeploymentFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Static analysis of a deployment before it is published.
 *
 * The report separates hard blockers from advisory warnings. It only reasons
 * about files and static references; it cannot execute JavaScript, so anything
 * built at runtime is reported as unverifiable rather than as safe.
 */
class SiteReadinessService
{
    /** @var list<string> */
    private const DOCUMENT_EXTENSIONS = ['html', 'htm'];

    /** @var list<string> */
    private const RUNTIME_MARKERS = ['<?php', '<?=', '<%', '@app.', '@extends', 'require("express")', "require('express')"];

    /**
     * @return array{
     *     ready: bool,
     *     entry: string|null,
     *     blockers: list<string>,
     *     warnings: list<string>,
     *     notices: list<string>,
     *     stats: array{files: int, size: int, documents: int, assets: int}
     * }
     */
    public function report(Deployment $deployment): array
    {
        $files = $deployment->files()->orderBy('path')->get();
        $blockers = [];
        $warnings = [];
        $notices = [];

        $entry = $this->entryPoint($files);
        if ($entry === null) {
            $blockers[] = 'Tidak ada index.html atau index.htm di root snapshot ini.';
        }

        $documents = $files->filter(fn (DeploymentFile $file): bool => $this->isDocument($file))->values();
        $assets = $files->count() - $documents->count();

        if ($documents->isEmpty()) {
            $blockers[] = 'Snapshot tidak berisi dokumen HTML apa pun.';
        }

        foreach ($documents as $document) {
            $contents = $this->read($deployment, $document);
            if ($contents === null) {
                continue;
            }

            foreach (self::RUNTIME_MARKERS as $marker) {
                if (str_contains($contents, $marker)) {
                    $blockers[] = "{$document->path} tampak membutuhkan pemrosesan server ({$marker}). Luncur hanya melayani file statis.";
                    break;
                }
            }

            $missing = $this->missingLocalReferences($deployment, $files, $document, $contents);
            foreach ($missing as $reference) {
                $warnings[] = "{$document->path} merujuk {$reference} yang tidak ada pada snapshot ini.";
            }

            if (preg_match('/<script\b[^>]*\btype\s*=\s*["\']module["\']/i', $contents) === 1) {
                $notices[] = "{$document->path} memakai ES module. Pastikan seluruh import relatif benar; Luncur tidak menggabungkan berkas.";
            }

            if (preg_match('/serviceWorker|navigator\.serviceWorker/i', $contents) === 1) {
                $notices[] = "{$document->path} mendaftarkan service worker. Service worker tidak aktif di dalam preview ber-sandbox.";
            }

            if (preg_match('/\bfetch\s*\(\s*["\']\/(?!\/)/i', $contents) === 1) {
                $notices[] = "{$document->path} memanggil fetch ke path root. URL yang dibentuk JavaScript tidak ditulis ulang otomatis.";
            }
        }

        foreach ($files as $file) {
            $extension = strtolower(pathinfo($file->path, PATHINFO_EXTENSION));
            if ($extension === 'php') {
                $blockers[] = "{$file->path} adalah berkas PHP dan tidak akan dieksekusi.";
            }
        }

        if ($deployment->file_count >= SiteDeploymentService::MAX_FILES) {
            $warnings[] = 'Jumlah file sudah mencapai batas maksimum, revisi berikutnya mungkin ditolak.';
        }

        if ($deployment->total_size >= SiteDeploymentService::MAX_EXTRACTED_BYTES) {
            $warnings[] = 'Ukuran snapshot sudah mendekati batas 50 MB.';
        }

        return [
            'ready' => $blockers === [],
            'entry' => $entry,
            'blockers' => array_values(array_unique($blockers)),
            'warnings' => array_values(array_unique($warnings)),
            'notices' => array_values(array_unique($notices)),
            'stats' => [
                'files' => $files->count(),
                'size' => (int) $deployment->total_size,
                'documents' => $documents->count(),
                'assets' => $assets,
            ],
        ];
    }

    /**
     * @param  Collection<int, DeploymentFile>  $files
     */
    private function entryPoint($files): ?string
    {
        foreach (['index.html', 'index.htm'] as $candidate) {
            $match = $files->first(
                fn (DeploymentFile $file): bool => mb_strtolower($file->path, 'UTF-8') === $candidate,
            );

            if ($match instanceof DeploymentFile) {
                return $match->path;
            }
        }

        return null;
    }

    private function isDocument(DeploymentFile $file): bool
    {
        return in_array(strtolower(pathinfo($file->path, PATHINFO_EXTENSION)), self::DOCUMENT_EXTENSIONS, true);
    }

    private function read(Deployment $deployment, DeploymentFile $file): ?string
    {
        $absolute = app(SiteDeploymentService::class)->directory($deployment->project, $deployment)
            .DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $file->path);

        if (! is_file($absolute) || $file->size > SiteDeploymentService::MAX_EDIT_BYTES) {
            return null;
        }

        $contents = @file_get_contents($absolute);

        return is_string($contents) ? $contents : null;
    }

    /**
     * @param  Collection<int, DeploymentFile>  $files
     * @return list<string>
     */
    private function missingLocalReferences(Deployment $deployment, $files, DeploymentFile $document, string $contents): array
    {
        $known = $files->map(fn (DeploymentFile $file): string => mb_strtolower($file->path, 'UTF-8'))->all();
        $directory = dirname($document->path);
        $missing = [];

        if (preg_match_all('/\b(?:src|href)\s*=\s*["\']([^"\']+)["\']/i', $contents, $matches) === 0) {
            return [];
        }

        foreach ($matches[1] as $reference) {
            $trimmed = trim($reference);
            if ($trimmed === '' || str_starts_with($trimmed, '#')
                || preg_match('#^(?:[a-z][a-z0-9+.-]*:|//)#i', $trimmed) === 1) {
                continue;
            }

            // A query string or fragment is not part of the file path. Matching
            // the raw reference reported every cache-busted or anchored link to
            // an existing file as missing.
            $target = explode('?', explode('#', $trimmed, 2)[0], 2)[0];
            if ($target === '') {
                continue;
            }

            $candidate = str_starts_with($target, '/')
                ? ltrim($target, '/')
                : ltrim(($directory === '.' ? '' : $directory.'/').$target, '/');

            $candidate = $this->normalize($candidate);
            if ($candidate === null || $candidate === '') {
                continue;
            }

            $lower = mb_strtolower($candidate, 'UTF-8');
            if (in_array($lower, $known, true)) {
                continue;
            }

            // Directory-style links resolve through an index document.
            if (in_array($lower.'/index.html', $known, true) || in_array($lower.'/index.htm', $known, true)) {
                continue;
            }

            $missing[] = $trimmed;
        }

        return array_values(array_unique($missing));
    }

    private function normalize(string $path): ?string
    {
        $segments = [];
        foreach (explode('/', str_replace('\\', '/', $path)) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                array_pop($segments);

                continue;
            }

            $segments[] = $segment;
        }

        $resolved = implode('/', $segments);

        return Str::length($resolved) > 512 ? null : $resolved;
    }
}
