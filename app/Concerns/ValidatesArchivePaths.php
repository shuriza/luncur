<?php

namespace App\Concerns;

use Illuminate\Validation\ValidationException;

/**
 * One rule for paths that arrive inside an archive.
 *
 * Both importers — the deployment importer and the portable backup importer —
 * unpack untrusted archives, so the safety rule has to be identical in both: a
 * path one of them rejects must never be accepted by the other. Windows device
 * names matter here for the same reason traversal does, because the shipped
 * platform is not the only one this runs on.
 */
trait ValidatesArchivePaths
{
    /**
     * Normalise and validate a relative path taken from an archive entry.
     *
     * Returns the normalised form (forward slashes, no surrounding slashes) so
     * callers do not repeat the rewrite and accidentally validate one string
     * while writing another.
     *
     * @throws ValidationException
     */
    protected function assertSafeArchivePath(
        string $path,
        string $field = 'upload',
        ?string $unsafeMessage = null,
        ?string $ambiguousMessage = null,
    ): string {
        $unsafe = $unsafeMessage ?? 'Arsip berisi path yang tidak aman.';
        $ambiguous = $ambiguousMessage ?? 'Arsip berisi path traversal atau path ambigu.';

        if (! mb_check_encoding($path, 'UTF-8') || mb_strlen($path, 'UTF-8') > 512 || str_starts_with($path, '/')) {
            throw ValidationException::withMessages([$field => $unsafe]);
        }

        $normalized = trim(str_replace('\\', '/', $path), '/');

        if ($normalized === '') {
            throw ValidationException::withMessages([$field => $unsafe]);
        }

        foreach (explode('/', $normalized) as $segment) {
            if ($segment === '' || mb_strlen($segment, 'UTF-8') > 255
                || preg_match('/[<>:"|?*\x00-\x1F\x7F]|[. ]$/u', $segment) === 1
                || preg_match('/^(?:CON|PRN|AUX|NUL|CLOCK\$|CONIN\$|CONOUT\$|COM[1-9¹²³]|LPT[1-9¹²³])$/iu', rtrim(explode('.', $segment, 2)[0], ' ')) === 1) {
                throw ValidationException::withMessages([$field => $ambiguous]);
            }
        }

        return $normalized;
    }
}
