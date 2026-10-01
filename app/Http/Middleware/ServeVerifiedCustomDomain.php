<?php

namespace App\Http\Middleware;

use App\Http\Controllers\SiteController;
use App\Models\Project;
use App\Services\ProjectAccessService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ServeVerifiedCustomDomain
{
    public function __construct(private ProjectAccessService $access) {}

    public function handle(Request $request, \Closure $next): Response
    {
        $applicationHost = parse_url((string) config('app.url'), PHP_URL_HOST);
        $contentHost = parse_url((string) config('luncur.content_origin'), PHP_URL_HOST);
        $host = strtolower($request->getHost());

        if (in_array($host, array_filter([strtolower((string) $applicationHost), strtolower((string) $contentHost), 'localhost']), true)) {
            return $next($request);
        }

        $project = $this->access->resolveHost($host);
        if (! $project instanceof Project || ! $project->isPubliclyServable()) {
            return $next($request);
        }

        $path = trim(str_replace('\\', '/', rawurldecode($request->getPathInfo())), '/');
        $response = app(SiteController::class)->serveCustomDomain(
            $request,
            $project,
            $path === '' ? null : $path,
        );

        return $response;
    }
}
