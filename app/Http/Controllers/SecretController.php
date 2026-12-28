<?php

namespace App\Http\Controllers;

use App\Enums\AuditAction;
use App\Models\Project;
use App\Models\Secret;
use App\Services\Audit\AuditLog;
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
        $this->projectRole($request, $project, 'manage');

        return Inertia::render('projects/secrets', [
            'project' => ['name' => $project->name, 'slug' => $project->slug],
            'file' => (string) config('hub.pipelines.file'),
            'secrets' => $project->secrets()->with('updatedBy:id,name')->orderBy('name')->get()->map(fn (Secret $secret) => [
                'id' => $secret->id,
                'name' => $secret->name,
                'updated_at' => $secret->updated_at->timestamp,
                'updated_by' => $secret->updatedBy?->name,
            ]),
        ]);
    }

    /**
     * Add a secret, or give a new value to the one that has this name.
     */
    public function store(Request $request, Project $project, AuditLog $audit): RedirectResponse
    {
        $this->projectRole($request, $project, 'manage');

        $data = $request->validate([
            'name' => ['required', 'string', 'regex:'.Secret::NAME_PATTERN, function (string $attribute, mixed $value, \Closure $fail) {
                if (Secret::isReservedName((string) $value)) {
                    $fail('This name is used by Hub or by the system. Choose another.');
                }
            }],
            'value' => ['required', 'string', 'max:16384'],
        ], [
            'name.regex' => 'Use capital letters, digits and underscores, starting with a letter: STRIPE_KEY.',
        ]);

        $secret = $project->secrets()->firstOrNew(['name' => $data['name']]);
        $secret->value = $data['value'];
        $secret->updated_by = $request->user()->id;
        $secret->save();
        $audit->record(AuditAction::SecretSet, $request->user(), $project, $secret->name);

        return back();
    }

    public function destroy(Request $request, Project $project, int $secret, AuditLog $audit): RedirectResponse
    {
        $this->projectRole($request, $project, 'manage');

        $deleted = $project->secrets()->whereKey($secret)->firstOrFail();
        $deleted->delete();
        $audit->record(AuditAction::SecretDeleted, $request->user(), $project, $deleted->name);

        return back();
    }
}
