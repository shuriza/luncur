<?php

use App\Http\Controllers\Api\DeploymentApiController;
use Illuminate\Support\Facades\Route;

/*
| Deployment API
|
| A JSON contract for CI pipelines. Authentication is a scoped bearer token;
| every response is JSON and no route here redirects.
*/

Route::middleware(['api', 'api.token', 'throttle:60,1'])->group(function (): void {
    Route::get('projects/{project}', [DeploymentApiController::class, 'show'])->name('api.projects.show');
    Route::post('projects/{project}/deployments', [DeploymentApiController::class, 'deploy'])->name('api.deployments.store');
    Route::post('projects/{project}/publish', [DeploymentApiController::class, 'publish'])->name('api.deployments.publish');
});
