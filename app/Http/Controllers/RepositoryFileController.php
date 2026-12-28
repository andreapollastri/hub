<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Repository;
use App\Services\Audit\AuditLog;
use App\Services\Git\GitException;
use App\Services\Git\GitRepository;
use App\Services\Packages\Composer\ComposerPackages;
use App\Services\Pipelines\PipelineTrigger;
use App\Services\Webhooks\WebhookDispatcher;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The web editor: change one file and commit it.
 */
class RepositoryFileController extends Controller
{
    public function edit(Request $request, Project $project, Repository $repository, string $path): Response
    {
        $role = $this->projectRole($request, $project, 'write');
        [$ref, $path, $commit, $content] = $this->editable($repository, $path);

        return Inertia::render('repositories/edit', RepositoryController::shared($project, $repository, $role) + [
            'revision' => $ref,
            'path' => $path,
            'base' => $commit,
            'content' => $content,
            'suggested_branch' => 'hub/edit-'.Str::slug(pathinfo($path, PATHINFO_FILENAME) ?: 'file').'-'.Str::lower(Str::random(4)),
        ]);
    }

    public function update(Request $request, Project $project, Repository $repository, string $path, PipelineTrigger $trigger, WebhookDispatcher $webhooks, AuditLog $audit): RedirectResponse
    {
        $this->projectRole($request, $project, 'write');
        [$ref, $path] = $this->editable($repository, $path);

        $data = $request->validate([
            'content' => ['present', 'nullable', 'string', 'max:'.config('hub.max_blob_bytes')],
            'message' => ['required', 'string', 'max:200'],
            'target' => ['required', 'in:current,new'],
            'branch' => ['nullable', 'required_if:target,new', 'string', 'max:120'],
            'base' => ['required', 'regex:/^[0-9a-f]{40,64}$/'],
        ]);

        $git = $repository->git();
        $new = $data['target'] === 'new';
        $branch = $new ? $data['branch'] : $ref;

        if ($new && ! GitRepository::isValidBranchName($branch)) {
            throw ValidationException::withMessages(['branch' => 'This is not a valid branch name.']);
        }

        // The edit starts from the commit the editor was opened on. For a new
        // branch that is always fine; for the current branch git refuses the
        // update when someone pushed in the meantime.
        abort_if($git->resolveCommit($data['base']) !== $data['base'], 422);

        try {
            $git->commitFile($branch, $data['base'], $path, (string) $data['content'], $data['message'], $request->user()->name, $request->user()->email, $new);
        } catch (GitException $e) {
            throw ValidationException::withMessages([$new && str_contains($e->getMessage(), 'branch') ? 'branch' : 'content' => $e->getMessage()]);
        }

        $repository->forceFill(['pushed_at' => now()])->save();

        // A commit from the editor is a push like any other.
        if (($commit = $git->resolveCommit($branch)) !== null) {
            $moved = [$new ? [] : ['refs/heads/'.$branch => $data['base']], ['refs/heads/'.$branch => $commit]];
            $audit->pushed($repository, $request->user(), ...$moved);
            rescue(fn () => $trigger->start($repository, $request->user(), $branch, 'branch', $commit, 'editor'));
            rescue(fn () => app(ComposerPackages::class)->pushed($repository));
            rescue(fn () => $webhooks->pushed($repository, $request->user(), ...$moved));
        }

        return to_route('repositories.blob', [$project, $repository, $branch.'/'.$path]);
    }

    /**
     * Only text files on a branch can be edited.
     *
     * @return array{0: string, 1: string, 2: string, 3: string} branch, path, commit id, content
     */
    private function editable(Repository $repository, string $path): array
    {
        $git = $repository->git();
        $branches = $git->branches();

        abort_if($branches === [], 404);

        [$ref, $path, $commit] = RepositoryController::locate($git, $branches, $repository, $path);
        $blob = $path === '' ? null : $git->blob($commit, $path);

        abort_if($blob === null || $blob['content'] === null || ! in_array($ref, $branches, true), 404);

        return [$ref, $path, $commit, $blob['content']];
    }
}
