<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Luncur ships one language. These assertions pin that decision: user-facing
 * framework strings resolve in Indonesian, no English catalogue exists to fall
 * back to, and the Indonesian catalogue stays structurally complete so a new
 * framework rule cannot silently reappear in English.
 */
class LocalizationTest extends TestCase
{
    public function test_the_application_locale_is_indonesian(): void
    {
        $this->assertSame('id', app()->getLocale());
        $this->assertSame('id', config('app.fallback_locale'));
    }

    public function test_no_english_catalogue_exists(): void
    {
        $this->assertDirectoryDoesNotExist(base_path('lang/en'));
    }

    public function test_framework_strings_resolve_in_indonesian(): void
    {
        $this->assertSame('Email atau kata sandi tidak cocok.', __('auth.failed'));
        $this->assertSame('Kata sandi Anda telah diatur ulang.', __('passwords.reset'));
        $this->assertStringContainsString('Berikutnya', __('pagination.next'));

        $required = __('validation.required', ['attribute' => 'email']);
        $this->assertStringContainsString('wajib diisi', $required);
        $this->assertStringContainsString('email', $required);

        $email = __('validation.email', ['attribute' => 'email']);
        $this->assertStringContainsString('alamat email', $email);
    }

    /**
     * Every key the framework ships must exist in the Indonesian catalogue.
     * A missing key would fall through to the framework's English default,
     * which is exactly the inconsistency this batch removes.
     */
    public function test_the_indonesian_catalogue_covers_every_framework_key(): void
    {
        foreach (['auth', 'passwords', 'pagination', 'validation'] as $file) {
            $framework = require base_path("vendor/laravel/framework/src/Illuminate/Translation/lang/en/{$file}.php");
            $localized = require base_path("lang/id/{$file}.php");

            $missing = array_diff(
                $this->flattenKeys($framework),
                $this->flattenKeys($localized),
            );

            $this->assertSame([], $missing, "lang/id/{$file}.php is missing: ".implode(', ', $missing));
        }
    }

    /**
     * @param  array<string, mixed>  $array
     * @return list<string>
     */
    private function flattenKeys(array $array, string $prefix = ''): array
    {
        $keys = [];

        foreach ($array as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;

            if (is_array($value)) {
                $keys = array_merge($keys, $this->flattenKeys($value, $path));

                continue;
            }

            $keys[] = $path;
        }

        return $keys;
    }
}
