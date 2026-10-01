<?php

namespace App\Http\Controllers;

use App\Services\HealthCheckService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Machine-readable readiness for a load balancer or uptime monitor.
 *
 * These endpoints are unauthenticated because the caller is infrastructure, not
 * a user. They therefore expose only status labels, never detail strings: an
 * exception message or a connection string must not be readable from outside.
 * The full report, with reasons, stays in `luncur:doctor` and the operator
 * panel, both of which require an operator account.
 */
class HealthController extends Controller
{
    public function __construct(private HealthCheckService $health) {}

    /**
     * Overall status, always `200` so a monitor can read the body. `status` is
     * `ok`, `degraded`, or `down`.
     */
    public function health(): JsonResponse
    {
        $report = $this->health->report();

        return response()->json([
            'status' => $report['status'],
            'checks' => array_map(
                fn (array $check): array => [
                    'status' => $check['status'],
                    'severity' => $check['severity'],
                ],
                $report['checks'],
            ),
        ]);
    }

    /**
     * Readiness gate for a load balancer: `200` when every critical component
     * is up, `503` otherwise. Advisory problems (queue backlog, log mailer) do
     * not take the instance out of rotation.
     */
    public function ready(): JsonResponse
    {
        $report = $this->health->report();
        $ready = $this->health->ready($report['checks']);

        return response()->json(
            ['ready' => $ready, 'status' => $report['status']],
            $ready ? Response::HTTP_OK : Response::HTTP_SERVICE_UNAVAILABLE,
        );
    }
}
