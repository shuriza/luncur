<?php

namespace App\Support;

use App\Services\SiteDeploymentService;

/**
 * The limits and content rules that define what a revision may contain.
 *
 * These live outside {@see SiteDeploymentService} because they
 * are referenced by controllers, form requests, and other services as well —
 * a single source means the upload limit in a validation rule and the limit
 * enforced during extraction can never drift apart.
 */
final class DeploymentRules
{
    public const MAX_UPLOAD_BYTES = 15 * 1024 * 1024;

    public const MAX_EXTRACTED_BYTES = 50 * 1024 * 1024;

    public const MAX_FILES = 2000;

    public const MAX_EDIT_BYTES = 2 * 1024 * 1024;

    /** @var array<string, string> */
    public const MIME_TYPES = [
        'css' => 'text/css',
        'htm' => 'text/html',
        'html' => 'text/html',
        'js' => 'text/javascript',
        'mjs' => 'text/javascript',
        'json' => 'application/json',
        'webmanifest' => 'application/manifest+json',
        'svg' => 'image/svg+xml',
        'xml' => 'application/xml',
        'txt' => 'text/plain',
        'md' => 'text/markdown',
        'wasm' => 'application/wasm',
    ];

    /** @var list<string> */
    public const EDITABLE_EXTENSIONS = ['css', 'htm', 'html', 'js', 'mjs', 'json', 'webmanifest', 'md', 'svg', 'txt', 'xml'];

    /**
     * Whether content is editable text rather than a binary payload.
     *
     * Both halves matter: invalid UTF-8 is not editable text, and a control
     * character means the bytes are a binary format that happens to decode.
     */
    public static function isText(string $content): bool
    {
        return mb_check_encoding($content, 'UTF-8')
            && preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $content) === 0;
    }

    public static function isEditableExtension(string $path): bool
    {
        return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::EDITABLE_EXTENSIONS, true);
    }

    public static function mimeTypeFor(string $extension): ?string
    {
        return self::MIME_TYPES[strtolower($extension)] ?? null;
    }
}
