<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Every application setting is documented where an operator can find it.
 *
 * A key that is read but never listed in `.env.example` is invisible to whoever
 * installs this: they cannot know it exists, let alone that it changes
 * behaviour. That gap is not hypothetical — `.env.example` here once carried a
 * duplicated key and a clobbered comment, which broke CI because CI copies the
 * example. This guard does not check the values, only that each key is present
 * and appears exactly once.
 *
 * Framework keys are excluded on purpose: Laravel ships dozens for drivers this
 * installation does not use, and documenting those would bury the handful that
 * actually belong to this application.
 */
class EnvironmentDocumentationTest extends TestCase
{
    public function test_every_application_env_key_is_documented_exactly_once(): void
    {
        $example = (string) File::get(base_path('.env.example'));
        $undocumented = [];
        $duplicated = [];

        foreach ($this->applicationKeys() as $key) {
            $occurrences = $this->occurrences($example, $key);

            if ($occurrences === 0) {
                $undocumented[] = $key;
            } elseif ($occurrences > 1) {
                $duplicated[] = $key;
            }
        }

        $this->assertSame(
            [],
            $undocumented,
            'Kunci berikut dibaca config tetapi tidak ada di .env.example: '.implode(', ', $undocumented),
        );
        $this->assertSame(
            [],
            $duplicated,
            'Kunci berikut ditulis lebih dari sekali di .env.example: '.implode(', ', $duplicated),
        );
    }

    /**
     * @return list<string>
     */
    private function applicationKeys(): array
    {
        $keys = [];

        foreach (array_merge([config_path()], [app_path()]) as $directory) {
            foreach (File::allFiles($directory) as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }

                preg_match_all(
                    "/env\(\s*'([A-Z0-9_]+)'/",
                    (string) File::get($file->getRealPath()),
                    $matches,
                );

                foreach ($matches[1] as $key) {
                    if (str_starts_with($key, 'LUNCUR_') || str_starts_with($key, 'WJPAY_')) {
                        $keys[$key] = true;
                    }
                }
            }
        }

        $found = array_keys($keys);
        sort($found);

        return $found;
    }

    private function occurrences(string $example, string $key): int
    {
        // A documented key is an assignment, not a mention inside a comment.
        preg_match_all('/^'.$key.'=/m', $example, $matches);

        return count($matches[0]);
    }
}
