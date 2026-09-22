<?php

namespace App\Exceptions;

use Illuminate\Validation\ValidationException;

/**
 * Raised when a mutation was prepared against a project version that has since
 * changed. The user's input must be preserved so they can retry deliberately.
 */
class StaleProjectException extends ValidationException
{
    public static function forField(string $field = 'base_version'): self
    {
        return static::withMessages([
            $field => 'Ruang kerja telah berubah sejak halaman ini dibuka. Muat ulang halaman sebelum mencoba lagi.',
        ]);
    }
}
