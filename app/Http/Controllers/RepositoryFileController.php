<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Repository;
use App\Services\Git\BranchRules;
use App\Services\Git\GitException;
use App\Services\Git\GitRepository;
use App\Services\Git\PushedSecrets;
use App\Services\Git\PushRecorder;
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
            'protected' => BranchRules::refusal($repository, $role, $ref),
            'suggested_branch' => 'hub/edit-'.Str::slug(pathinfo($path, PATHINFO_FILENAME) ?: 'file').'-'.Str::lower(Str::random(4)),
        ]);
    }

    public function update(Request $request, Project $project, Repository $repository, string $path, PushRecorder $pushes, PushedSecrets $allowed): RedirectResponse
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

        if ($new && ! GitRepository::isValidBranchName($branch)) {
            throw ValidationException::withMessages(['branch' => 'This is not a valid branch name.']);
        }

        if ($refusal = BranchRules::refusal($repository, $role, $branch)) {
            throw ValidationException::withMessages([$new ? 'branch' : 'content' => $refusal]);
        }

        $secrets = $repository->refuse_secrets ? PushedSecrets::added($content, (string) $data['content'], $path) : [];

        if ($secrets !== [] && ! $request->boolean('allow_secrets')) {
            throw ValidationException::withMessages(['secrets' => $secrets[0]['title'].' on line '.$secrets[0]['line'].'. Once it is in the history, everybody who reads the code has it.']);
        }

        // The edit starts from the commit the editor was opened on. For a new
        // branch that is always fine; for the current branch git refuses the
        // update when someone pushed in the meantime.
        abort_if($git->resolveCommit($data['base']) !== $data['base'], 422);

        $before = $git->refs();

        try {
            $git->commitFile($branch, $data['base'], $path, (string) $data['content'], $data['message'], $request->user()->name, $request->user()->email, $new);
        } catch (GitException $e) {
            throw ValidationException::withMessages([$new && str_contains($e->getMessage(), 'branch') ? 'branch' : 'content' => $e->getMessage()]);
        }

        $allowed->record($repository, $request->user(), $secrets);
        // A commit from the editor is a push like any other
        $pushes->record($repository, $request->user(), $before, 'editor');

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
