<?php

namespace App\Http\Controllers\Api;

use App\Models\AuditEvent;
use App\Models\Project;
use App\Services\Audit\AuditLines;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/** The security log of a project, for its owners. */
class AuditController extends Controller
{
    public function __invoke(Request $request, Project $project): AnonymousResourceCollection
    {
        [$query] = AuditLines::of($project, $this->projectRole($request, $project), $request->only('action', 'person'));

        return $this->page($query->simplePaginate($this->perPage($request)), fn (AuditEvent $event) => [
            'id' => $event->id,
            'action' => $event->action->value,
            'label' => $event->action->label(),
            'person' => $event->actor,
            'repository' => $event->repository?->slug,
            'subject' => $event->subject,
            'details' => $event->details,
            'door' => $event->door,
            'ip' => $event->ip,
            'program' => $event->agent,
            'created_at' => $event->created_at->timestamp,
        ]);
    }
}
