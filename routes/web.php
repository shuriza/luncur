<?php

use App\Http\Controllers\AccountPlanController;
use App\Http\Controllers\ActivityController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DeploymentController;
use App\Http\Controllers\DeploymentFileController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\OperatorController;
use App\Http\Controllers\ProjectBackupController;
use App\Http\Controllers\ProjectConfigurationController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\ProjectDomainController;
use App\Http\Controllers\ProjectMemberController;
use App\Http\Controllers\ProjectPreviewShareController;
use App\Http\Controllers\ReleaseApprovalController;
use App\Http\Controllers\ScheduledPublicationController;
use App\Http\Controllers\SiteController;
use App\Http\Controllers\StorageController;
use App\Http\Controllers\TrashController;

Route::inertia('/', 'welcome')->name('home');

/*
 * Readiness probes for a load balancer or uptime monitor. Unauthenticated by
 * design — the caller is infrastructure — so they report status labels only,
 * never the reasons. Those live in `luncur:doctor` and the operator panel.
 */
Route::get('healthz', [HealthController::class, 'health'])->name('health');
Route::get('readyz', [HealthController::class, 'ready'])->name('ready');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');
    Route::get('activity', ActivityController::class)->name('activity.index');
    Route::get('settings/plans', [AccountPlanController::class, 'index'])->name('plans.index');
    // A plan change is initiated by the account holder, not an operator. The
    // provider decides whether that means a payment or a recorded request.
    Route::post('settings/plans/checkout', [AccountPlanController::class, 'checkout'])
        ->middleware('throttle:10,1')
        ->name('plans.checkout');
    // Where a provider that returns payment detail (rather than a hosted page)
    // shows it, and where the browser polls until the callback confirms payment.
    Route::get('settings/plans/pending/{session}', [AccountPlanController::class, 'pending'])
        ->name('plans.pending');
    Route::get('settings/plans/pending/{session}/status', [AccountPlanController::class, 'pendingStatus'])
        ->name('plans.pending.status');
    Route::get('storage', [StorageController::class, 'index'])->name('storage.index');
    Route::post('storage/prune', [StorageController::class, 'prune'])->name('storage.prune');
    Route::post('storage/inspect', [StorageController::class, 'inspect'])->name('storage.inspect');
    // Trashed projects are what this page lists; the binding has to see them so
    // the permanent purge is reachable at all (and only for trashed projects).
    Route::post('storage/projects/{project}/purge', [StorageController::class, 'purgeProject'])
        ->withTrashed()
        ->name('storage.projects.purge');

    Route::get('operator', [OperatorController::class, 'index'])->name('operator.index');
    Route::post('operator/projects/{project}/suspend', [OperatorController::class, 'suspend'])
        ->name('operator.suspend');
    Route::post('operator/projects/{project}/resume', [OperatorController::class, 'resume'])
        ->name('operator.resume');
    Route::delete('operator/projects/{project}', [OperatorController::class, 'purgeProject'])
        ->withTrashed()
        ->name('operator.purge');
    // The platform-wide maintenance pass is an operator action: it deletes
    // artefacts that belong to every tenant, not just the caller's.
    Route::post('operator/storage/prune', [StorageController::class, 'prunePlatform'])
        ->name('operator.storage.prune');
    Route::patch('operator/accounts/{user}/plan', [AccountPlanController::class, 'change'])
        ->middleware('throttle:10,1')
        ->name('operator.accounts.plan');
    // An override outranks both the assigned plan and any subscription, so it
    // is a separate, recorded action with a required reason, and it can be
    // cleared to restore exactly the previous state.
    Route::patch('operator/accounts/{user}/entitlement-override', [AccountPlanController::class, 'setOverride'])
        ->middleware('throttle:10,1')
        ->name('operator.accounts.override');
    Route::delete('operator/accounts/{user}/entitlement-override', [AccountPlanController::class, 'clearOverride'])
        ->middleware('throttle:10,1')
        ->name('operator.accounts.override.clear');

    // Importing a backup creates a project, so it carries the same limiter as
    // project creation; otherwise the ceiling is trivially bypassed by
    // importing archives instead of using the create form.
    Route::post('backups/import', [ProjectBackupController::class, 'import'])
        ->middleware('throttle:project-creation')
        ->name('backups.import');

    Route::post('projects', [ProjectController::class, 'store'])
        ->middleware('throttle:project-creation')
        ->name('projects.store');
    Route::get('projects/{project}', [ProjectController::class, 'show'])->name('projects.show');
    Route::get('projects/{project}/analytics.csv', [ProjectController::class, 'downloadAnalytics'])
        ->name('projects.analytics.download');
    Route::get('projects/{project}/members', [ProjectMemberController::class, 'index'])->name('projects.members.index');
    Route::post('projects/{project}/members/invitations', [ProjectMemberController::class, 'invite'])->name('projects.members.invite');
    Route::delete('projects/{project}/members/{member}', [ProjectMemberController::class, 'remove'])->name('projects.members.remove');
    Route::delete('projects/{project}/members/invitations/{invitation}', [ProjectMemberController::class, 'revoke'])->name('projects.members.revoke');
    Route::patch('projects/{project}', [ProjectController::class, 'update'])->name('projects.update');
    Route::delete('projects/{project}', [ProjectController::class, 'destroy'])->name('projects.destroy');
    Route::post('projects/{project}/duplicate', [ProjectController::class, 'duplicate'])
        ->middleware('throttle:project-creation')
        ->name('projects.duplicate');

    Route::post('projects/{project}/deployments', [DeploymentController::class, 'store'])
        ->middleware('throttle:deployments')
        ->name('deployments.store');

    Route::post('projects/{project}/deployments/{deployment}/publish', [DeploymentController::class, 'publish'])
        ->name('deployments.publish');
    Route::post('projects/{project}/deployments/{deployment}/restore', [DeploymentController::class, 'restore'])
        ->name('deployments.restore');
    Route::post('projects/{project}/unpublish', [DeploymentController::class, 'unpublish'])
        ->name('deployments.unpublish');
    // The review gate is opt-in; these routes exist whether or not a project
    // turned it on, and the service refuses them when it is off.
    Route::post('projects/{project}/deployments/{deployment}/approval', [ReleaseApprovalController::class, 'request'])
        ->name('releases.approval.request');
    Route::post('projects/{project}/approvals/{approval}/approve', [ReleaseApprovalController::class, 'approve'])
        ->name('releases.approval.approve');
    Route::post('projects/{project}/approvals/{approval}/reject', [ReleaseApprovalController::class, 'reject'])
        ->name('releases.approval.reject');

    // Publishing later carries the same ability as publishing now, so these
    // are authorized by `publish`, not by a separate scheduling permission.
    Route::post('projects/{project}/deployments/{deployment}/schedule', [ScheduledPublicationController::class, 'store'])
        ->name('deployments.schedule');
    Route::delete('projects/{project}/schedules/{schedule}', [ScheduledPublicationController::class, 'destroy'])
        ->name('schedules.destroy');

    Route::post('projects/{project}/configuration', [ProjectConfigurationController::class, 'update'])
        ->name('projects.configuration');
    Route::post('projects/{project}/site-password', [ProjectConfigurationController::class, 'updateSitePassword'])
        ->name('projects.site-password.update');
    Route::delete('projects/{project}/site-password', [ProjectConfigurationController::class, 'clearSitePassword'])
        ->name('projects.site-password.destroy');
    Route::post('projects/{project}/webhook', [ProjectConfigurationController::class, 'updateWebhook'])
        ->name('projects.webhook');
    Route::post('projects/{project}/webhook/rotate', [ProjectConfigurationController::class, 'rotateWebhookSecret'])
        ->name('projects.webhook.rotate');
    // A retry uses the project's current callback and the same settings ability.
    Route::post('projects/{project}/webhook/deliveries/{webhookDelivery}/retry', [ProjectConfigurationController::class, 'retryWebhookDelivery'])
        ->scopeBindings()
        ->middleware('throttle:10,1')
        ->name('projects.webhook.deliveries.retry');

    Route::get('projects/{project}/deployments/{deployment}/download', [DeploymentController::class, 'download'])
        ->name('deployments.download');
    Route::get('projects/{project}/deployments/{deployment}/backup', [ProjectBackupController::class, 'download'])
        ->name('deployments.backup');
    Route::get('projects/{project}/deployments/{deployment}/compare', [DeploymentController::class, 'compare'])
        ->name('deployments.compare');
    Route::get('projects/{project}/deployments/{deployment}/diff', [DeploymentController::class, 'diff'])
        ->name('deployments.diff');
    Route::get('projects/{project}/deployments/{deployment}/preview/{path?}', [SiteController::class, 'historical'])
        ->where('path', '.*')
        ->name('deployments.preview');

    // Every one of these copies the working directory and re-hashes it, so they
    // carry the same ceiling as an upload.
    Route::put('projects/{project}/files/{file}', [DeploymentFileController::class, 'update'])
        ->middleware('throttle:file-mutations')
        ->name('files.update');
    Route::post('projects/{project}/files', [DeploymentFileController::class, 'store'])
        ->middleware('throttle:file-mutations')
        ->name('files.store');
    Route::post('projects/{project}/files/batch', [DeploymentFileController::class, 'batch'])
        ->middleware('throttle:file-mutations')
        ->name('files.batch');
    Route::post('projects/{project}/files/assets', [DeploymentFileController::class, 'uploadAssets'])
        ->middleware('throttle:file-mutations')
        ->name('files.assets');
    Route::post('projects/{project}/files/batch-update', [DeploymentFileController::class, 'batchUpdate'])
        ->middleware('throttle:file-mutations')
        ->name('files.batch-update');
    Route::patch('projects/{project}/files/{file}', [DeploymentFileController::class, 'rename'])
        ->middleware('throttle:file-mutations')
        ->name('files.rename');
    Route::delete('projects/{project}/files/{file}', [DeploymentFileController::class, 'destroy'])
        ->middleware('throttle:file-mutations')
        ->name('files.destroy');

    Route::post('projects/{project}/shares', [ProjectPreviewShareController::class, 'store'])
        ->name('shares.store');
    Route::delete('projects/{project}/shares/{share}', [ProjectPreviewShareController::class, 'destroy'])
        ->name('shares.destroy');

    Route::post('projects/{project}/domains', [ProjectDomainController::class, 'store'])->name('domains.store');
    Route::post('projects/{project}/domains/{domain}/verify', [ProjectDomainController::class, 'verify'])
        ->middleware('throttle:domain-verification')
        ->name('domains.verify');
    Route::delete('projects/{project}/domains/{domain}', [ProjectDomainController::class, 'destroy'])
        ->name('domains.destroy');

    Route::get('projects/{project}/preview/{path?}', [SiteController::class, 'preview'])
        ->where('path', '.*')
        ->name('projects.preview');

    Route::get('trash', TrashController::class)->name('trash.index');
    Route::post('trash/{project}/restore', [ProjectController::class, 'restore'])
        ->withTrashed()
        ->name('projects.restore');
    Route::delete('trash/{project}', [ProjectController::class, 'purge'])
        ->withTrashed()
        ->name('projects.purge');
});

Route::get('invitations/{token}', [ProjectMemberController::class, 'acceptPage'])->name('invitations.show');

Route::middleware(['auth', 'verified'])->group(function (): void {
    Route::post('invitations/{token}', [ProjectMemberController::class, 'accept'])->name('invitations.accept');
});

Route::get('s/{project}/{path?}', [SiteController::class, 'public'])
    ->where('path', '.*')
    ->name('sites.show');

Route::post('s/{project}/__luncur/unlock', [SiteController::class, 'unlock'])
    ->name('sites.unlock');

Route::get('sh/{token}/{path?}', [SiteController::class, 'share'])
    ->where('path', '.*')
    ->name('shares.show');

Route::get('p/{token}/{path?}', [SiteController::class, 'capability'])
    ->where('path', '.*')
    ->name('sites.preview');

Route::get('v/{project}/{deployment}/__luncur/{access}/{path?}', [SiteController::class, 'signedAsset'])
    ->where('access', '[0-9]{10}\.[a-f0-9]{64}')
    ->where('path', '.*')
    ->name('sites.signed-asset');

Route::get('v/{project}/{deployment}/{path?}', [SiteController::class, 'versioned'])
    ->where('path', '.*')
    ->name('sites.versioned');

require __DIR__.'/settings.php';
