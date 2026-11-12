<?php

namespace App\Services;

use App\Models\Deployment;
use App\Models\DeploymentFile;
use App\Models\Project;

/**
 * Bounded line diff between two revisions.
 *
 * Only text files are compared line by line. Binary files, and files above the
 * size or line budget, are reported by hash and size instead of being loaded
 * into the browser. Rendering is left to the client, which must escape the
 * content; this service never returns markup.
 */
class DeploymentDiffService
{
    public const MAX_DIFF_BYTES = 262144;

    public const MAX_DIFF_LINES = 2000;

    /** Maximum LCS cells allocated by the bounded line diff. */
    public const MAX_DIFF_CELLS = 250000;

    /**
     * @return array{
     *     path: string,
     *     status: string,
     *     mode: 'text'|'summary',
     *     reason: string|null,
     *     beforeLines: list<string>,
     *     afterLines: list<string>,
     *     lines: list<array{type: string, before: int|null, after: int|null, text: string}>
     * }
     */
    public function diff(Project $project, Deployment $base, Deployment $target, string $path): array
    {
        $before = $base->files()->where('path', $path)->first();
        $after = $target->files()->where('path', $path)->first();

        $status = match (true) {
            $before === null => 'added',
            $after === null => 'removed',
            $before->sha256 !== $after->sha256 => 'modified',
            default => 'unchanged',
        };

        $result = [
            'path' => $path,
            'status' => $status,
            'mode' => 'summary',
            'reason' => null,
            'beforeLines' => [],
            'afterLines' => [],
            'lines' => [],
        ];

        if ($status === 'unchanged') {
            $result['reason'] = 'Isi file sama pada kedua revisi.';

            return $result;
        }

        /*
         * A file that exists on only one side is not unreadable — it is simply
         * absent on the other side. Diff it against empty content so an added or
         * removed file is shown as such, instead of being reported as binary or
         * oversized because one read returned null.
         */
        $beforeText = $before === null ? '' : $this->readText($project, $base, $before);
        $afterText = $after === null ? '' : $this->readText($project, $target, $after);

        if (! is_string($beforeText) || ! is_string($afterText)) {
            $result['reason'] = 'File ini tidak dapat dibandingkan per baris (biner atau terlalu besar).';

            return $result;
        }

        $beforeLines = $this->split($beforeText);
        $afterLines = $this->split($afterText);

        if (count($beforeLines) > self::MAX_DIFF_LINES || count($afterLines) > self::MAX_DIFF_LINES) {
            $result['reason'] = 'File terlalu panjang untuk dibandingkan di peramban. Unduh revisi untuk memeriksa seluruh isi.';

            return $result;
        }

        if (count($beforeLines) * count($afterLines) > self::MAX_DIFF_CELLS) {
            $result['reason'] = 'Kombinasi baris terlalu besar untuk dibandingkan dengan aman. Unduh revisi untuk memeriksa seluruh isi.';

            return $result;
        }

        $result['mode'] = 'text';
        $result['beforeLines'] = $beforeLines;
        $result['afterLines'] = $afterLines;
        $result['lines'] = $this->lineDiff($beforeLines, $afterLines);

        return $result;
    }

    /**
     * Classic longest-common-subsequence diff, bounded by MAX_DIFF_LINES so the
     * quadratic table cannot grow without limit.
     *
     * @param  list<string>  $before
     * @param  list<string>  $after
     * @return list<array{type: string, before: int|null, after: int|null, text: string}>
     */
    private function lineDiff(array $before, array $after): array
    {
        $n = count($before);
        $m = count($after);

        $table = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));

        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $table[$i][$j] = $before[$i] === $after[$j]
                    ? $table[$i + 1][$j + 1] + 1
                    : max($table[$i + 1][$j], $table[$i][$j + 1]);
            }
        }

        $lines = [];
        $i = 0;
        $j = 0;

        while ($i < $n && $j < $m) {
            if ($before[$i] === $after[$j]) {
                $lines[] = ['type' => 'same', 'before' => $i + 1, 'after' => $j + 1, 'text' => $before[$i]];
                $i++;
                $j++;

                continue;
            }

            if ($table[$i + 1][$j] >= $table[$i][$j + 1]) {
                $lines[] = ['type' => 'removed', 'before' => $i + 1, 'after' => null, 'text' => $before[$i]];
                $i++;

                continue;
            }

            $lines[] = ['type' => 'added', 'before' => null, 'after' => $j + 1, 'text' => $after[$j]];
            $j++;
        }

        while ($i < $n) {
            $lines[] = ['type' => 'removed', 'before' => $i + 1, 'after' => null, 'text' => $before[$i]];
            $i++;
        }

        while ($j < $m) {
            $lines[] = ['type' => 'added', 'before' => null, 'after' => $j + 1, 'text' => $after[$j]];
            $j++;
        }

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function split(string $contents): array
    {
        // Preserve line endings semantics without inventing or dropping a final
        // empty line: only the separator is normalised for comparison.
        $normalized = str_replace(["\r\n", "\r"], "\n", $contents);

        return explode("\n", $normalized);
    }

    private function readText(Project $project, Deployment $deployment, ?DeploymentFile $file): ?string
    {
        if ($file === null || $file->size > self::MAX_DIFF_BYTES) {
            return null;
        }

        $key = app(ContentStore::class)->fileKey(
            app(DeploymentCommitter::class)->prefix($project, $deployment),
            $file->path,
        );
        $contents = app(ContentStore::class)->read($key);
        if (! is_string($contents) || mb_check_encoding($contents, 'UTF-8') === false) {
            return null;
        }

        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $contents) === 1) {
            return null;
        }

        return $contents;
    }
}
