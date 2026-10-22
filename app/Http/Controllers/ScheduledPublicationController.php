<?php

namespace App\Http\Controllers;

use App\Http\Requests\ScheduleReleaseRequest;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\ScheduledPublication;
use App\Services\ScheduledPublicationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;

/**
 * Publishing at a future time.
 *
 * Scheduling is the same act as publishing, only deferred, so it carries the
 * same ability — `publish` — rather than a new one. An actor who may not
 * publish now must not be able to arrange for it to happen while nobody is
 * watching.
 *
 * There is no index: pending schedules are already part of the project page,
 * which is where the owner schedules and cancels them.
 */
class ScheduledPublicationController extends Controller
{
    public function __construct(private ScheduledPublicationService $schedules) {}

    public function store(ScheduleReleaseRequest $request, Project $project, Deployment $deployment): RedirectResponse
    {
        Gate::authorize('publish', $project);
        abort_unless($deployment->project_id === $project->id, 404);

        $this->schedules->schedule(
            project: $project,
            actor: $request->user(),
            deployment: $deployment,
            publishAt: Carbon::parse($request->validated('publish_at')),
            // Captured now, so a routing change made while the schedule waits
            // cannot alter what eventually goes live.
            configuration: $project->servingConfiguration(),
            note: $request->validated('note'),
        );

        return back()->with('success', 'Publikasi dijadwalkan.');
    }

    public function destroy(Request $request, Project $project, ScheduledPublication $schedule): RedirectResponse
    {
        Gate::authorize('publish', $project);

        $this->schedules->cancel($project, $request->user(), $schedule);

        return back()->with('success', 'Publikasi terjadwal dibatalkan.');
    }
}
