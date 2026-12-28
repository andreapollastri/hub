<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Repository;
use App\Services\Git\BranchRules;
use App\Services\Git\FileEditor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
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
            'protected' => BranchRules::refusal($repository, $role, $ref),
            'suggested_branch' => 'edit/'.Str::slug(pathinfo($path, PATHINFO_FILENAME) ?: 'file').'-'.Str::lower(Str::random(4)),
        ]);
    }

    public function update(Request $request, Project $project, Repository $repository, string $path, FileEditor $files): RedirectResponse
    {
        $role = $this->projectRole($request, $project, 'write');
        [$ref, $path, , $content] = $this->editable($repository, $path);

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

        // The edit starts from the commit the editor was opened on
        abort_if($git->resolveCommit($data['base']) !== $data['base'], 422);

        $files->commit($repository, $role, $request->user(), $branch, $data['base'], $new, $path, $content, (string) $data['content'], $data['message'], $request->boolean('allow_secrets'));

        if ($new && $request->boolean('propose')) {
            return redirect()->to('/projects/'.$repository->fullName().'/pulls/new?'.http_build_query(['source' => $branch, 'target' => $ref]));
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
