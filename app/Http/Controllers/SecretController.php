<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Secret;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The secrets of a project, for its pipelines. Owners and maintainers set
 * and delete them. Nobody reads one back: not from this page, not from any
 * other, and the value never leaves the server towards a browser.
 */
class SecretController extends Controller
{
    public function index(Request $request, Project $project): Response
    {
        $role = $this->projectRole($request, $project, 'manage');

        return Inertia::render('projects/secrets', ProjectController::shared($project, $role) + [
            'file' => (string) config('hub.pipelines.file'),
            'secrets' => $project->secrets()->with('updatedBy:id,name')->orderBy('name')->get()->map(fn (Secret $secret) => [
                'id' => $secret->id,
                'name' => $secret->name,
                'updated_at' => $secret->updated_at->timestamp,
                'updated_by' => $secret->updatedBy?->name,
            ]),
        ]);
    }

    public function store(Request $request, Project $project): RedirectResponse
    {
        $this->projectRole($request, $project, 'manage');
        Secret::put($project, $request->only('name', 'value'), $request->user());

        return back();
    }

    public function destroy(Request $request, Project $project, int $secret): RedirectResponse
    {
        $this->projectRole($request, $project, 'manage');
        $project->secrets()->findOrFail($secret)->forget($request->user());

        return back();
    }
}
