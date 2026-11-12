<?php

namespace App\Services;

use App\Models\Deployment;
use App\Models\DeploymentFile;
use App\Models\Project;
use App\Models\ProjectSlug;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Turns a deployment snapshot into an HTTP response.
 *
 * The serving rules are deliberately explicit:
 *  - `static` routing returns 404 for unknown paths;
 *  - `spa` routing falls back to the root document, but only for document
 *    requests, never for a missing asset.
 *
 * The content disk owns the final byte stream. On an object store this is a
 * streamed response with correct size/type headers; on a local disk it is the
 * adapter response, without pretending the object key has a filesystem path.
 *
 * HTML and CSS are rewritten so root-relative URLs resolve under the project
 * prefix. Only those two file types are rewritten; URLs assembled at runtime by
 * JavaScript are out of scope and documented as such.
 */
class SiteResponseService
{
    /** Maximum HTML/CSS payload rewritten in memory for a single response. */
    public const MAX_REWRITE_BYTES = 4194304;

    /**
     * Marks a response as served content.
     *
     * The security-header middleware must not treat a redirect out of served
     * content, or a served asset, as an application response — doing so adds
     * `X-Frame-Options: SAMEORIGIN` and frames the preview shut. Detecting the
     * marker explicitly is reliable; sniffing the policy text for the word
     * "sandbox" was neither, because a redirect carries no policy and an
     * application CSP could legitimately contain the word.
     */
    public const CONTENT_MARKER_HEADER = 'X-Luncur-Content';

    public const CONTENT_MARKER = '1';

    public function __construct(private DeploymentCommitter $committer) {}

    /**
     * @param  array{routing: string, not_found: string|null, redirects?: list<array{from: string, to: string, status: int}>}  $configuration
     */
    public function response(
        Project $project,
        Deployment $deployment,
        ?string $requestedPath = null,
        array $configuration = ['routing' => 'static', 'not_found' => null],
        string $assetPrefix = '',
        ?string $redirectPrefix = null,
    ): Response|BinaryFileResponse|StreamedResponse {
        $path = $this->normalizePath($requestedPath);
        foreach ($configuration['redirects'] ?? [] as $rule) {
            if ($rule['from'] !== '/'.$path) {
                continue;
            }

            $prefix = $redirectPrefix ?? ($assetPrefix !== '' ? $assetPrefix : '/s/'.rawurlencode($project->slug).'/');
            $target = implode('/', array_map('rawurlencode', explode('/', ltrim($rule['to'], '/'))));
            $query = request()->server->getString('QUERY_STRING');

            return response('', $rule['status'], [
                'Location' => $prefix.$target.($query !== '' ? '?'.$query : ''),
                // Even a permanent redirect must stop working when a share is
                // revoked or its project is unpublished. Do not cache access.
                'Cache-Control' => 'no-store, private',
                'Referrer-Policy' => 'no-referrer',
                'X-Content-Type-Options' => 'nosniff',
                // A redirect out of served content is still served content, so
                // it carries the marker and the sandbox policy: without them it
                // would be mistaken for an application response and framed shut.
                'Content-Security-Policy' => $this->contentSecurityPolicy(),
                self::CONTENT_MARKER_HEADER => self::CONTENT_MARKER,
            ]);
        }

        $file = $this->findFile($deployment, $path);
        $status = 200;

        if ($file === null) {
            $fallback = $this->fallbackFile($deployment, $path, $configuration);
            if ($fallback === null) {
                abort(404);
            }

            [$file, $status] = $fallback;
        }

        $headers = $this->headers($file);

        if (($this->isHtml($file) || $this->isCss($file)) && $file->size <= self::MAX_REWRITE_BYTES) {
            $key = app(ContentStore::class)->fileKey(
                $this->committer->prefix($project, $deployment),
                $file->path,
            );
            $contents = app(ContentStore::class)->read($key);
            abort_unless($contents !== null, 404);
            $prefix = $assetPrefix !== '' ? $assetPrefix : '/s/'.rawurlencode($project->slug).'/';
            $contents = $this->isHtml($file)
                ? $this->rewriteHtml($contents, $prefix, $file->path)
                : $this->rewriteCss($contents, $prefix);

            return response($contents, $status, $headers);
        }

        // Large HTML/CSS remains streamable instead of being copied into PHP
        // memory and passed through regex rewriting. It is still served with
        // the same sandbox policy; authors should keep root-relative assets in
        // smaller entry documents when rewrite support is required.
        $key = app(ContentStore::class)->fileKey(
            $this->committer->prefix($project, $deployment),
            $file->path,
        );
        $headers['Content-Length'] ??= (string) $file->size;
        $response = app(ContentStore::class)->disk()->response($key, null, $headers);
        $response->setStatusCode($status);

        return $response;
    }

    /**
     * Resolve a project by any slug it has ever held.
     */
    public function resolveBySlug(string $slug): ?Project
    {
        $reservation = ProjectSlug::query()->whereKey($slug)->first();

        if ($reservation !== null) {
            $project = Project::withTrashed()->find($reservation->project_id);

            // A previous address stays reserved so nobody else can claim it,
            // but it no longer serves content: only the canonical slug does.
            return $project instanceof Project && $project->slug === $slug ? $project : null;
        }

        $project = Project::withTrashed()->where('slug', $slug)->first();

        return $project instanceof Project ? $project : null;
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

    private function findFile(Deployment $deployment, string $path): ?DeploymentFile
    {
        $query = $deployment->files();

        if ($path === '') {
            return $this->indexFile($deployment, '');
        }

        $file = (clone $query)->where('path', $path)->first();
        if ($file instanceof DeploymentFile) {
            return $file;
        }

        return $this->indexFile($deployment, $path.'/');
    }

    private function indexFile(Deployment $deployment, string $prefix): ?DeploymentFile
    {
        foreach (['index.html', 'index.htm'] as $index) {
            $file = $deployment->files()
                ->whereRaw('LOWER(path) = ?', [strtolower($prefix.$index)])
                ->first();

            if ($file instanceof DeploymentFile) {
                return $file;
            }
        }

        return null;
    }

    /**
     * @param  array{routing: string, not_found: string|null, redirects?: list<array{from: string, to: string, status: int}>}  $configuration
     * @return array{0: DeploymentFile, 1: int}|null
     */
    private function fallbackFile(Deployment $deployment, string $path, array $configuration): ?array
    {
        // A document request under SPA routing is the application's own route,
        // so it must win over the 404 document. Checking `not_found` first made
        // configuring a 404 page silently disable SPA routing entirely.
        if ($configuration['routing'] === 'spa' && $this->looksLikeDocument($path)) {
            $index = $this->indexFile($deployment, '');
            if ($index !== null) {
                return [$index, 200];
            }
        }

        if ($configuration['not_found'] !== null) {
            $document = $deployment->files()->where('path', $configuration['not_found'])->first();
            if ($document instanceof DeploymentFile) {
                return [$document, 404];
            }
        }

        return null;
    }

    /**
     * Whether a request is for a page rather than an asset.
     *
     * An explicitly named `.html`/`.htm` file is still a page: counting it as an
     * asset made a multi-page share look like a single visit. The SPA fallback
     * keeps the narrower rule, where any extension means the request is for an
     * asset and must not silently receive the shell.
     */
    public function isDocumentRequest(?string $path): bool
    {
        $path = $path ?? '';

        if ($this->looksLikeDocument($path)) {
            return true;
        }

        return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['html', 'htm'], true);
    }

    private function looksLikeDocument(string $path): bool
    {
        if ($path === '') {
            return true;
        }

        $last = basename($path);

        return ! str_contains($last, '.');
    }

    /**
     * @return array<string, string>
     */
    private function headers(DeploymentFile $file): array
    {
        return [
            'Content-Type' => $this->contentType($file),
            'Content-Security-Policy' => $this->contentSecurityPolicy(),
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
            'Access-Control-Allow-Origin' => '*',
            // An explicit marker, not a guess from the policy text: the
            // security-header middleware uses it to tell served content apart
            // from application responses.
            self::CONTENT_MARKER_HEADER => self::CONTENT_MARKER,
        ];
    }

    /**
     * Uploaded content runs sandboxed without `allow-same-origin`, so it cannot
     * reach the application's cookies or storage even when it shares the origin.
     *
     * `frame-ancestors` is what allows the preview to embed it. Content on the
     * application origin is framed by that same origin, but content on a
     * separate origin is framed by the application, which `'self'` alone would
     * forbid — so the application origin is named explicitly.
     */
    private function contentSecurityPolicy(): string
    {
        $ancestors = "'self'";

        $origin = (string) config('luncur.content_origin', '');
        if ($origin !== '') {
            $appOrigin = rtrim((string) config('app.url'), '/');
            if ($appOrigin !== '' && $appOrigin !== rtrim($origin, '/')) {
                $ancestors .= ' '.$appOrigin;
            }
        }

        return 'sandbox allow-scripts allow-forms allow-popups allow-modals; '
            ."default-src * data: blob: 'unsafe-inline' 'unsafe-eval'; "
            ."frame-ancestors {$ancestors}";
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
            '/\b(src|href|action|poster|formaction|data|background)\s*=\s*(["\'])\/(?!\/)([^"\']*)\2/i',
            static fn (array $match): string => $match[1].'='.$match[2].$prefix.$match[3].$match[2],
            $html,
        ) ?? $html;

        // `<meta http-equiv="refresh" content="0;url=/next">` carries its URL
        // inside an attribute value, so the attribute pattern above cannot see
        // it. Only a `url=` directive is rewritten; description and Open Graph
        // metadata are prose and stay untouched.
        $html = preg_replace_callback(
            '/\bcontent\s*=\s*(["\'])([^"\']*)\1/is',
            fn (array $match): string => 'content='.$match[1].$this->rewriteRefreshUrl($match[2], $prefix).$match[1],
            $html,
        ) ?? $html;

        // `srcset` cannot be covered by the attribute pattern above: the
        // attribute is a comma-separated candidate list, not a single URL.
        $html = preg_replace_callback(
            '/\bsrcset\s*=\s*(["\'])(.*?)\1/is',
            fn (array $match): string => 'srcset='.$match[1].$this->rewriteSrcset($match[2], $prefix).$match[1],
            $html,
        ) ?? $html;

        // A style attribute and a <style> block carry CSS, so they need the
        // same treatment as a .css file. Without this, backgrounds and fonts
        // referenced by root-relative URL silently 404.
        $html = preg_replace_callback(
            '/\bstyle\s*=\s*(["\'])(.*?)\1/is',
            fn (array $match): string => 'style='.$match[1].$this->rewriteCss($match[2], $prefix).$match[1],
            $html,
        ) ?? $html;

        $html = preg_replace_callback(
            '/(<style\b[^>]*>)(.*?)(<\/style>)/is',
            fn (array $match): string => $match[1].$this->rewriteCss($match[2], $prefix).$match[3],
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
                $value = $match[4] ?? $match[3] ?? '';
                if (preg_match('#^(?:[a-z][a-z0-9+.-]*:|/)#i', $value) === 1) {
                    return $match[0];
                }

                $quote = $match[2] ?? '"';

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

    /**
     * Rewrite the target of a `<meta http-equiv="refresh">` directive.
     *
     * The directive is a `content` value, so it needs its own pass. A value
     * with no `url=` in it is returned unchanged.
     */
    private function rewriteRefreshUrl(string $value, string $prefix): string
    {
        if (stripos($value, 'url=') === false) {
            return $value;
        }

        return preg_replace_callback(
            '/\burl\s*=\s*(["\']?)\/(?!\/)([^"\';]*)\1/i',
            static fn (array $match): string => 'url='.$match[1].$prefix.$match[2].$match[1],
            $value,
        ) ?? $value;
    }

    /**
     * Rewrite the root-relative candidates of a `srcset` attribute.
     *
     * Each candidate is a URL followed by an optional descriptor, so only the
     * URL part is touched. Candidates that are absolute, protocol-relative or a
     * data URL are left alone.
     */
    private function rewriteSrcset(string $value, string $prefix): string
    {
        return implode(', ', array_map(
            static function (string $candidate) use ($prefix): string {
                $trimmed = trim($candidate);

                if ($trimmed === '' || preg_match('#^/(?!/)#', $trimmed) !== 1) {
                    return $trimmed;
                }

                return preg_replace('#^/#', $prefix, $trimmed, 1) ?? $trimmed;
            },
            explode(',', $value),
        ));
    }

    private function rewriteCss(string $css, string $prefix): string
    {
        $css = preg_replace_callback(
            '/url\(\s*(["\']?)\/(?!\/)([^)"\']+)\1\s*\)/i',
            static fn (array $match): string => 'url('.$match[1].$prefix.$match[2].$match[1].')',
            $css,
        ) ?? $css;

        return preg_replace_callback(
            '/@import\s+(["\'])\/(?!\/)([^"\']+)\1/i',
            static fn (array $match): string => '@import '.$match[1].$prefix.$match[2].$match[1],
            $css,
        ) ?? $css;
    }
}
