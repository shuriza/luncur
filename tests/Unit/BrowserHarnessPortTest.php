<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * One port, spelled the same way everywhere in the browser harness.
 *
 * The suite starts its own server on a chosen port, and three places must agree
 * on that number: the server itself, the Playwright base URL, and the readiness
 * probe. They cannot import from each other, because Playwright loads the config
 * and the server script on its own, so the port is spelled out in each — and when
 * they disagree the server listens on one port while the tests drive another.
 * That fails as a thirty-second timeout with no mention of a port, which is a
 * miserable thing to debug.
 *
 * This guard reads the three files and asserts they resolve the port the same
 * way. It asserts the expression, not the number, so the default can still be
 * changed deliberately in all three at once.
 */
class BrowserHarnessPortTest extends TestCase
{
    public function test_every_part_of_the_browser_harness_resolves_the_port_the_same_way(): void
    {
        // The literal default, whatever the quoting style in each file.
        $defaults = [];

        foreach ([
            'tests/browser/server.mjs',
            'playwright.config.ts',
            'tests/browser/fixtures.ts',
        ] as $file) {
            $contents = (string) File::get(base_path($file));

            preg_match(
                '/BROWSER_PORT\s*\?\?\s*[\'"]([0-9]+)[\'"]/',
                $contents,
                $matches,
            );

            $defaults[$file] = $matches[1] ?? null;
        }

        $this->assertSame(
            [],
            array_keys(array_filter($defaults, fn (?string $port): bool => $port === null)),
            'Berkas ini tidak menyebut porta harness browser secara langsung: '
            .implode(', ', array_keys(array_filter($defaults, fn (?string $port): bool => $port === null))),
        );

        // One default, not three that happen to agree today.
        $distinct = array_unique(array_values($defaults));
        $this->assertCount(
            1,
            $distinct,
            'Harness browser memakai lebih dari satu porta bawaan: '
            .implode(', ', array_map(fn (string $file): string => $file.'='.$defaults[$file], array_keys($defaults))),
        );
    }

    public function test_the_browser_suite_does_not_default_to_the_development_server_port(): void
    {
        $config = (string) File::get(base_path('playwright.config.ts'));

        // :8000 is where `composer dev` serves. The suite starts its own server,
        // so sharing that port would make the two fight over it.
        $this->assertStringNotContainsString("?? '8000'", $config);
    }
}
