<?php

namespace App\Http\Controllers;

use App\Enums\ProjectStack;
use App\Models\Project;
use App\Models\Repository;
use App\Services\ProjectEditor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ProjectSettingsController extends Controller
{
    public function __construct(private readonly ProjectEditor $editor) {}

    public function edit(Request $request, Project $project): Response
    {
        $role = $this->ownsProject($request, $project);

        return Inertia::render('projects/settings', ProjectController::shared($project, $role) + [
            'stack' => $project->stack->value,
            'stacks' => ProjectStack::options(),
            'repositories' => $project->repositories()->orderBy('slug')->get()->map(fn (Repository $repository) => ['slug' => $repository->slug, 'description' => $repository->description]),
            'packages_count' => $project->packages()->count(),
        ]);
    }

    public function update(Request $request, Project $project): RedirectResponse
    {
        $this->ownsProject($request, $project);
        $this->editor->update($project, $request->validate(ProjectEditor::rules($project), ProjectEditor::messages()), $request->user());

        return to_route('projects.settings', $project);
    }

    public function destroy(Request $request, Project $project): RedirectResponse
    {
        $this->ownsProject($request, $project);
        $this->editor->delete($project, (string) $request->input('confirmation'), $request->user());

        return to_route('projects.index');
    }
}
