<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\AuditEvent;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The security log of one person: what was done with their account. */
class ActivityController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $events = AuditEvent::where(fn ($query) => $query->where('user_id', $request->user()->id)->orWhere('person_id', $request->user()->id))->with(['project:id,name,slug', 'repository:id,slug'])->latest('id')->simplePaginate(50);

        return Inertia::render('settings/activity', [
            'events' => collect($events->items())->map->present(),
            'previous' => $events->previousPageUrl(),
            'next' => $events->nextPageUrl(),
            'days' => (int) config('hub.audit.days'),
        ]);
    }
}
