<?php

use App\Http\Controllers\Api\BillingWebhookController;
use App\Http\Controllers\Api\DeploymentApiController;
use App\Http\Controllers\Api\WijayaPayWebhookController;
use Illuminate\Support\Facades\Route;

/*
|| Deployment API
||
|| A JSON contract for CI pipelines. Authentication is a scoped bearer token;
|| every response is JSON and no route here redirects.
*/

/*
 * `api.token` is ordered ahead of `throttle` by the middleware priority list in
 * bootstrap/app.php, so the limiter counts the resolved token rather than the
 * caller's address; see the comment there for why the order cannot be declared
 * in this file.
 */
Route::middleware(['api', 'api.token', 'throttle:60,1'])->group(function (): void {
    Route::get('projects/{project}', [DeploymentApiController::class, 'show'])->name('api.projects.show');
    Route::post('projects/{project}/deployments', [DeploymentApiController::class, 'deploy'])->name('api.deployments.store');
    Route::get('projects/{project}/deployments/{deployment}', [DeploymentApiController::class, 'deploymentStatus'])->name('api.deployments.status');
    Route::post('projects/{project}/publish', [DeploymentApiController::class, 'publish'])->name('api.deployments.publish');
});

/*
 * Billing webhook. Unauthenticated by session/token by design — the caller is a
 * payment provider — so it is verified by a shared-secret HMAC over the raw
 * body instead, and refused outright when no secret is configured. It is
 * throttled because it is a public endpoint that can write subscription state.
 */
Route::middleware(['api', 'throttle:120,1'])
    ->post('billing/webhook', [BillingWebhookController::class, 'handle'])
    ->name('api.billing.webhook');

/*
 * WijayaPay callback. Its own endpoint because the payload and the signature
 * scheme are the provider's, not the neutral one above. It verifies the
 * provider's `X-Signature` and answers in the exact shape the provider expects.
 */
Route::middleware(['api', 'throttle:120,1'])
    ->post('billing/wijayapay', [WijayaPayWebhookController::class, 'handle'])
    ->name('api.billing.wijayapay');
