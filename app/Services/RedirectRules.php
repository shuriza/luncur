<?php

namespace App\Services;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class RedirectRules
{
    /** @return list<array{from: string, to: string, status: int}> */
    public function normalize(mixed $rules): array
    {
        Validator::make(['configuration' => ['redirects' => $rules]], [
            'configuration.redirects' => ['present', 'array', 'list', 'max:50'],
            'configuration.redirects.*' => ['required', 'array:from,to,status'],
            'configuration.redirects.*.from' => ['required', 'string', 'max:512'],
            'configuration.redirects.*.to' => ['required', 'string', 'max:512'],
            'configuration.redirects.*.status' => ['required', 'integer', 'in:301,302'],
        ])->validate();

        /** @var list<array{from: string, to: string, status: int|string}> $rules */
        $normalized = [];
        $targets = [];
        foreach ($rules as $index => $rule) {
            $from = $this->path($rule['from'], "configuration.redirects.{$index}.from");
            $to = $this->path($rule['to'], "configuration.redirects.{$index}.to");
            if (isset($targets[$from])) {
                throw ValidationException::withMessages([
                    "configuration.redirects.{$index}.from" => 'Path asal sudah digunakan oleh aturan lain.',
                ]);
            }

            $targets[$from] = $to;
            $normalized[] = ['from' => $from, 'to' => $to, 'status' => (int) $rule['status']];
        }

        foreach ($normalized as $index => $rule) {
            $seen = [];
            $path = $rule['from'];
            while (isset($targets[$path])) {
                if (isset($seen[$path])) {
                    throw ValidationException::withMessages([
                        "configuration.redirects.{$index}.to" => 'Aturan redirect membentuk loop. Pilih tujuan lain.',
                    ]);
                }
                $seen[$path] = true;
                $path = $targets[$path];
            }
        }

        return $normalized;
    }

    private function path(string $path, string $field): string
    {
        if (! str_starts_with($path, '/')
            || str_contains($path, '//')
            || preg_match('/[\\\\?#%*\x00-\x20\x7f]/', $path)
            || array_intersect(explode('/', $path), ['.', '..']) !== []) {
            throw ValidationException::withMessages([
                $field => 'Gunakan path internal seperti /halaman, tanpa URL eksternal, query, fragmen, wildcard, atau encoding persen.',
            ]);
        }

        return rtrim($path, '/') ?: '/';
    }
}
