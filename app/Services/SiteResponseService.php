<?php

namespace App\Services;

use App\Models\DeploymentFile;
use App\Models\Project;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class SiteResponseService
{
    public function __construct(private SiteDeploymentService $deployments) {}

    public function response(
        Project $project,
        ?string $requestedPath = null,
        bool $requirePublished = true,
        ?string $assetPrefix = null,
    ): Response|BinaryFileResponse {
        abort_unless((! $requirePublished || $project->is_published) && $project->currentDeployment, 404);

        $path = $this->normalizePath($requestedPath);
        $file = $this->findFile($project, $path);
        abort_unless($file, 404);

        $absolute = $this->deployments->directory($project, $project->currentDeployment)
            .DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $file->path);
        abort_unless(File::isFile($absolute), 404);

        $headers = [
            'Content-Type' => $this->contentType($file),
            'Content-Security-Policy' => "sandbox allow-scripts allow-forms allow-popups allow-modals; default-src * data: blob: 'unsafe-inline' 'unsafe-eval'; frame-ancestors 'self'",
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
            'Access-Control-Allow-Origin' => '*',
        ];

        if ($this->isHtml($file) || $this->isCss($file)) {
            $contents = File::get($absolute);
            $prefix = $assetPrefix ?? ($requirePublished
                ? '/s/'.rawurlencode($project->slug).'/'
                : '/projects/'.rawurlencode($project->slug).'/preview/');
            $contents = $this->isHtml($file)
                ? $this->rewriteHtml($contents, $prefix, $file->path)
                : $this->rewriteCss($contents, $prefix);

            return response($contents, 200, $headers);
        }

        return response()->file($absolute, $headers);
    }

    private function normalizePath(?string $path): string
    {
        $path = str_replace('\\', '/', rawurldecode($path ?? ''));
        $path = trim($path, '/');

        if ($path === '') {
            return '';
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                abort(404);
            }
        }

        return $path;
    }

    private function findFile(Project $project, string $path): ?DeploymentFile
    {
        $query = $project->currentDeployment->files();
        $file = (clone $query)->where('path', $path)->first();

        if ($file) {
            return $file;
        }

        $prefix = $path === '' ? '' : $path.'/';

        foreach (['index.html', 'index.htm'] as $index) {
            $file = (clone $query)->whereRaw('LOWER(path) = ?', [strtolower($prefix.$index)])->first();
            if ($file) {
                return $file;
            }
        }

        return null;
    }

    private function contentType(DeploymentFile $file): string
    {
        $extension = strtolower(pathinfo($file->path, PATHINFO_EXTENSION));
        $mimeType = SiteDeploymentService::MIME_TYPES[$extension] ?? $file->mime_type;

        if (str_starts_with($mimeType, 'text/') || in_array($mimeType, ['application/json', 'application/manifest+json', 'application/xml'], true)) {
            return $mimeType.'; charset=UTF-8';
        }

        return $mimeType;
    }

    private function isHtml(DeploymentFile $file): bool
    {
        return in_array(strtolower(pathinfo($file->path, PATHINFO_EXTENSION)), ['html', 'htm'], true);
    }

    private function isCss(DeploymentFile $file): bool
    {
        return strtolower(pathinfo($file->path, PATHINFO_EXTENSION)) === 'css';
    }

    private function rewriteHtml(string $html, string $prefix, string $path): string
    {
        $html = preg_replace_callback(
            '/\\b(src|href|action|poster)\\s*=\\s*(["\'])\\/(?!\\/)([^"\']*)\\2/i',
            static fn (array $match): string => $match[1].'='.$match[2].$prefix.$match[3].$match[2],
            $html,
        ) ?? $html;

        $directory = dirname($path);
        $directoryBase = $prefix.($directory === '.' ? '' : implode('/', array_map('rawurlencode', explode('/', $directory))).'/');
        $documentBase = $directoryBase.(preg_match('/^index\.html?$/i', basename($path)) === 1 ? '' : rawurlencode(basename($path)));
        $escapedDirectoryBase = htmlspecialchars($directoryBase, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $baseCount = 0;
        $html = preg_replace_callback(
            '/(<base\b[^>]*\bhref\s*=\s*)(?:(["\'])(.*?)\2|([^\s>]+))/i',
            static function (array $match) use ($escapedDirectoryBase): string {
                $value = $match[4] ?? $match[3];
                if (preg_match('#^(?:[a-z][a-z0-9+.-]*:|/)#i', $value) === 1) {
                    return $match[0];
                }

                $quote = $match[2] ?: '"';

                return $match[1].$quote.$escapedDirectoryBase.$value.$quote;
            },
            $html,
            count: $baseCount,
        ) ?? $html;

        if ($baseCount > 0) {
            return $html;
        }

        $base = '<base href="'.htmlspecialchars($documentBase, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'">';
        $html = preg_replace_callback('/<head\b[^>]*>/i', static fn (array $match): string => $match[0].$base, $html, 1, $headCount) ?? $html;
        if ($headCount > 0) {
            return $html;
        }

        $html = preg_replace_callback('/<html\b[^>]*>/i', static fn (array $match): string => $match[0].'<head>'.$base.'</head>', $html, 1, $htmlCount) ?? $html;
        if ($htmlCount > 0) {
            return $html;
        }

        $html = preg_replace_callback('/<!doctype\b[^>]*>/i', static fn (array $match): string => $match[0].$base, $html, 1, $doctypeCount) ?? $html;

        return $doctypeCount > 0 ? $html : $base.$html;
    }

    private function rewriteCss(string $css, string $prefix): string
    {
        $css = preg_replace_callback(
            '/url\\(\\s*(["\']?)\\/(?!\\/)([^)"\']+)\\1\\s*\\)/i',
            static fn (array $match): string => 'url('.$match[1].$prefix.$match[2].$match[1].')',
            $css,
        ) ?? $css;

        return preg_replace_callback(
            '/@import\\s+(["\'])\\/(?!\\/)([^"\']+)\\1/i',
            static fn (array $match): string => '@import '.$match[1].$prefix.$match[2].$match[1],
            $css,
        ) ?? $css;
    }
}
