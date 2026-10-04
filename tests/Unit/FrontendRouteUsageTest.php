<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\File;
use SplFileInfo;
use Tests\TestCase;

/**
 * Route URLs in the frontend must come from Wayfinder, not hand-built strings.
 *
 * A hand-built path is a silent contract: renaming a route in `routes/` breaks
 * the UI with no type error anywhere, and nothing fails until a user clicks.
 * The generated helpers turn that into a compile error instead.
 *
 * This guard reads the source rather than the build, so it fails at review time
 * rather than in production. It deliberately only looks for *application*
 * routes: third-party URLs, `#fragment` anchors, and Wayfinder calls are all
 * left alone.
 */
class FrontendRouteUsageTest extends TestCase
{
    /**
     * First path segments that belong to this application.
     *
     * A literal starting with one of these is an app route. Anything else —
     * `https://…`, `#templates`, `/v/…` asset prefixes — is not.
     *
     * @var list<string>
     */
    private const APP_SEGMENTS = [
        'projects', 'trash', 'storage', 'operator', 'dashboard', 'activity',
        'settings', 'shares', 'domains', 'files', 'backups', 'invitations',
        'deployments', 'login', 'logout', 'register', 'password', 'user',
    ];

    public function test_frontend_does_not_hand_build_application_route_paths(): void
    {
        $offenders = [];

        foreach ($this->frontendFiles() as $file) {
            $contents = File::get($file->getPathname());

            foreach ($this->stringLiterals($contents) as $literal) {
                if ($this->isApplicationRoutePath($literal)) {
                    $offenders[] = $this->relative($file).': "'.$literal.'"';
                }
            }
        }

        $this->assertSame([], $offenders, "Build these with Wayfinder helpers instead of literal paths:\n".implode("\n", $offenders));
    }

    /**
     * @return list<SplFileInfo>
     */
    private function frontendFiles(): array
    {
        $files = [];

        foreach ([
            resource_path('js/pages'),
            resource_path('js/components'),
            resource_path('js/layouts'),
            resource_path('js/hooks'),
        ] as $directory) {
            if (! File::isDirectory($directory)) {
                continue;
            }

            foreach (File::allFiles($directory) as $file) {
                if (in_array($file->getExtension(), ['ts', 'tsx'], true)) {
                    $files[] = $file;
                }
            }
        }

        return $files;
    }

    /**
     * String literals that could be a route: single-quoted, double-quoted, and
     * template literals with no interpolation.
     *
     * Interpolated template literals are skipped because their static prefix
     * alone cannot prove an offence, and a template literal that *does* start
     * with an app route is already caught by the same-prefix plain cases in
     * practice. False negatives are acceptable here; false positives are not.
     *
     * @return list<string>
     */
    private function stringLiterals(string $contents): array
    {
        $literals = [];

        // Single- and double-quoted strings.
        if (preg_match_all('/(?<![\w$])[\'"]([^\'"\n]+)[\'"]/', $contents, $matches) !== false) {
            foreach ($matches[1] as $literal) {
                $literals[] = $literal;
            }
        }

        // Backtick strings with no `${}` interpolation.
        if (preg_match_all('/`([^`$\n]+)`/', $contents, $matches) !== false) {
            foreach ($matches[1] as $literal) {
                $literals[] = $literal;
            }
        }

        return $literals;
    }

    private function isApplicationRoutePath(string $literal): bool
    {
        if (! str_starts_with($literal, '/') || str_starts_with($literal, '//')) {
            return false;
        }

        $segment = explode('/', ltrim($literal, '/'))[0] ?? '';

        // An asset or asset-prefix path, not an application route.
        if (in_array($segment, ['v', 's', 'sh', 'p', 'build', 'fonts', 'images', 'assets', 'vendor'], true)) {
            return false;
        }

        return in_array($segment, self::APP_SEGMENTS, true);
    }

    private function relative(SplFileInfo $file): string
    {
        return str_replace(base_path().DIRECTORY_SEPARATOR, '', $file->getPathname());
    }
}
