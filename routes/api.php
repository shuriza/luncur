<?php

use App\Http\Controllers\Api\DeploymentApiController;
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
