<?php

namespace App\Http\Controllers;

use App\Enums\AuditAction;
use App\Models\Project;
use App\Services\Audit\AuditLines;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The security log of a project, for its owners: it says who read and changed
 * the code, and the addresses they came from.
 */
class AuditController extends Controller
{
    public function index(Request $request, Project $project): Response
    {
        [$query, $filters] = AuditLines::of($project, $this->projectRole($request, $project), $request->only('action', 'person'));
        $events = $query->simplePaginate(50)->withQueryString();

        return Inertia::render('projects/audit', ProjectController::shared($project, $project->roleOf($request->user())) + [
            'events' => collect($events->items())->map->present(),
            'previous' => $events->previousPageUrl(),
            'next' => $events->nextPageUrl(),
            'filters' => $filters,
            'actions' => AuditAction::projectOptions(),
            'people' => $project->members()->orderBy('name')->get()->map(fn ($member) => ['value' => (string) $member->id, 'label' => $member->name]),
            'days' => (int) config('hub.audit.days'),
        ]);
    }

    /** The same lines, for a spreadsheet or for whoever keeps them for longer. */
    public function export(Request $request, Project $project): StreamedResponse
    {
        [$query] = AuditLines::of($project, $this->projectRole($request, $project), $request->only('action', 'person'));

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['time', 'action', 'person', 'repository', 'subject', 'door', 'ip', 'program'], escape: '');

            foreach ($query->lazy(500) as $event) {
                fputcsv($out, array_map(self::cell(...), [
                    $event->created_at->toIso8601String(), $event->action->value, $event->actor, $event->repository->slug ?? Str::after((string) $event->about, '/'), $event->subject, $event->door, $event->ip, $event->agent,
                ]), escape: '');
            }

            fclose($out);
        }, $project->slug.'-audit.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** A spreadsheet runs a cell that starts like a formula, and a branch can be called anything. */
    private static function cell(?string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', (string) $value) === 1 ? "'".$value : (string) $value;
    }
}
