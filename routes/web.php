<?php

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DeploymentController;
use App\Http\Controllers\DeploymentFileController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\SiteController;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'welcome')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');
    Route::post('projects', [ProjectController::class, 'store'])->name('projects.store');
    Route::get('projects/{project}', [ProjectController::class, 'show'])->name('projects.show');
    Route::patch('projects/{project}', [ProjectController::class, 'update'])->name('projects.update');
    Route::delete('projects/{project}', [ProjectController::class, 'destroy'])->name('projects.destroy');
    Route::post('projects/{project}/deployments', [DeploymentController::class, 'store'])->name('deployments.store');
    Route::get('projects/{project}/deployments/{deployment}/download', [DeploymentController::class, 'download'])
        ->name('deployments.download');
    Route::get('projects/{project}/deployments/{deployment}/compare', [DeploymentController::class, 'compare'])
        ->name('deployments.compare');
    Route::post('projects/{project}/deployments/{deployment}/rollback', [DeploymentController::class, 'rollback'])
        ->name('deployments.rollback');
    Route::put('projects/{project}/files/{file}', [DeploymentFileController::class, 'update'])
        ->name('files.update');
    Route::get('projects/{project}/preview/{path?}', [SiteController::class, 'preview'])
        ->where('path', '.*')
        ->name('projects.preview');
});

Route::get('s/{project}/{path?}', [SiteController::class, 'public'])
    ->where('path', '.*')
    ->name('sites.show');

Route::get('p/{token}/{path?}', [SiteController::class, 'capability'])
    ->where('path', '.*')
    ->name('sites.preview');

require __DIR__.'/settings.php';
