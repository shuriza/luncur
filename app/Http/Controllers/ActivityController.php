<?php

namespace App\Http\Controllers;

use App\Models\ActivityEvent;
use App\Support\ActivityActions;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Durable, paginated activity feed across every project owned by the user.
 *
 * Complements the transient toast: a failed or slow operation remains visible
 * after the redirect.
 */
class ActivityController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $user = $request->user();
        $projectIds = $user->projects()->withTrashed()->pluck('id');

        $events = ActivityEvent::query()
            ->where(function ($query) use ($projectIds, $user): void {
                $query->whereIn('project_id', $projectIds)
                    ->orWhere(function ($inner) use ($user): void {
                        $inner->whereNull('project_id')->where('actor_id', $user->id);
                    });
            })
            ->with(['actor:id,name', 'project:id,name,slug'])
            ->latest('id')
            ->paginate(30)
            ->withQueryString();

        return Inertia::render('activity/index', [
            'events' => $events->through(fn (ActivityEvent $event): array => [
                'id' => $event->id,
                'action' => $event->action,
                // The label travels with the event so the feed never renders a
                // raw identifier for an action the platform knows about.
                'label' => ActivityActions::label($event->action),
                'isPlatform' => ActivityActions::isPlatform($event->action),
                'details' => $event->details,
                'actor' => $event->actor?->name,
                'project' => $event->project ? [
                    // The dashboard addresses projects by id, so the feed must
                    // carry it; a slug link 404s on every row.
                    'id' => $event->project->id,
                    'name' => $event->project->name,
                    'slug' => $event->project->slug,
                ] : null,
                'createdAt' => $event->created_at?->toIso8601String(),
            ]),
        ]);
    }
}
