<?php

namespace App\Http\Controllers;

use App\Enums\ProjectRole;
use App\Models\Project;
use App\Models\Repository;
use App\Services\Git\GitRepository;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Process\Process;

class RepositoryController extends Controller
{
    public function store(Request $request, Project $project): RedirectResponse
    {
        $this->projectRole($request, $project, 'manage');

        $request->merge(['slug' => Str::lower(trim((string) $request->input('name')))]);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'slug' => [
                'regex:/^[a-z0-9][a-z0-9._-]*$/',
                'not_regex:/\.git$/',
                Rule::notIn(Repository::RESERVED_SLUGS),
                Rule::unique('repositories', 'slug')->where('project_id', $project->id),
            ],
            'description' => ['nullable', 'string', 'max:200'],
            'readme' => ['boolean'],
        ], [
            'slug.regex' => 'Use lowercase letters, digits, dots, dashes and underscores, starting with a letter or digit.',
            'slug.not_regex' => 'The name cannot end in .git.',
            'slug.not_in' => 'This name is reserved.',
            'slug.unique' => 'This project already has a repository with this name.',
        ]);

        $repository = $project->repositories()->create([
            'name' => $data['slug'],
            'slug' => $data['slug'],
            'description' => $data['description'] ?? null,
            'default_branch' => 'main',
        ]);

        $git = GitRepository::init($repository->storagePath(), $repository->default_branch);

        if ($request->boolean('readme')) {
            $readme = '# '.$repository->name."\n".($repository->description ? "\n".$repository->description."\n" : '');
            $git->commitFile($repository->default_branch, null, 'README.md', $readme, 'Initial commit', $request->user()->name, $request->user()->email);
            $repository->forceFill(['pushed_at' => now()])->save();
        }

        return to_route('repositories.show', [$project, $repository]);
    }

    /**
     * The code browser: a directory at a branch, tag or commit.
     */
    public function show(Request $request, Project $project, Repository $repository, string $path = ''): Response|RedirectResponse
    {
        $role = $this->projectRole($request, $project);
        $git = $repository->git();
        $branches = $git->branches();

        if ($branches === []) {
            return Inertia::render('repositories/show', $this->shared($project, $repository, $role) + [
                'empty' => true,
                'branches' => [],
                'revision' => $repository->default_branch,
                'path' => '',
                'entries' => [],
                'latest' => null,
            ]);
        }

        [$ref, $path, $commit] = $this->locate($git, $branches, $repository, $path);
        $entries = $git->tree($commit, $path);

        if ($entries === null) {
            abort_if($git->blob($commit, $path, 0) === null, 404);

            return to_route('repositories.blob', [$project, $repository, $ref.'/'.$path]);
        }

        $lookups = (int) config('hub.tree_commit_lookups');

        foreach ($entries as $i => $entry) {
            $entries[$i]['commit'] = $i < $lookups
                ? Cache::rememberForever('hub:last-commit:'.$repository->storage_key.':'.$commit.':'.sha1($entry['path']), fn () => $git->lastCommit($commit, $entry['path']))
                : null;
        }

        return Inertia::render('repositories/show', $this->shared($project, $repository, $role) + [
            'empty' => false,
            'branches' => $branches,
            'revision' => $ref,
            'path' => $path,
            'entries' => $entries,
            'latest' => $git->lastCommit($commit, $path),
        ]);
    }

    /**
     * One file at a branch, tag or commit.
     */
    public function blob(Request $request, Project $project, Repository $repository, string $path): Response
    {
        $role = $this->projectRole($request, $project);
        $git = $repository->git();
        $branches = $git->branches();

        abort_if($branches === [], 404);

        [$ref, $path, $commit] = $this->locate($git, $branches, $repository, $path);
        $blob = $path === '' ? null : $git->blob($commit, $path);

        abort_if($blob === null, 404);

        return Inertia::render('repositories/blob', $this->shared($project, $repository, $role) + [
            'branches' => $branches,
            'revision' => $ref,
            'path' => $path,
            'file' => [
                'size' => $blob['size'],
                'content' => $blob['content'],
                'binary' => $blob['binary'],
                'too_large' => $blob['too_large'],
            ],
            'latest' => $git->lastCommit($commit, $path),
            'editable' => $role->canWrite() && $blob['content'] !== null && in_array($ref, $branches, true),
        ]);
    }

    /**
     * Download a branch, tag or commit as a ZIP.
     */
    public function archive(Request $request, Project $project, Repository $repository, string $ref): StreamedResponse
    {
        $this->projectRole($request, $project);
        $git = $repository->git();
        $commit = $git->resolveCommit($ref);

        abort_if($commit === null, 404);

        $name = $repository->slug.'-'.preg_replace('/[^A-Za-z0-9._-]+/', '-', $ref);
        $process = $git->archive($commit, $name);

        return response()->streamDownload(function () use ($process) {
            $process->start();

            foreach ($process->getIterator(Process::ITER_SKIP_ERR) as $chunk) {
                echo $chunk;
                flush();
            }
        }, $name.'.zip', ['Content-Type' => 'application/zip']);
    }

    /**
     * Split "feature/login/app/Models" into a revision and a path. Branch
     * names may contain slashes, so the longest matching branch wins.
     *
     * @param  list<string>  $branches
     * @return array{0: string, 1: string, 2: string} revision, path, commit id
     */
    public static function locate(GitRepository $git, array $branches, Repository $repository, string $rest): array
    {
        $rest = trim($rest, '/');
        $ref = null;
        $path = '';

        if ($rest === '') {
            $ref = in_array($repository->default_branch, $branches, true) ? $repository->default_branch : $branches[0];
        } else {
            usort($branches, fn (string $a, string $b) => strlen($b) <=> strlen($a));

            foreach ($branches as $branch) {
                if ($rest === $branch || str_starts_with($rest, $branch.'/')) {
                    $ref = $branch;
                    $path = substr($rest, strlen($branch) + 1) ?: '';
                    break;
                }
            }

            if ($ref === null) {
                [$ref, $path] = array_pad(explode('/', $rest, 2), 2, '');
            }
        }

        $commit = $git->resolveCommit($ref);
        $path = GitRepository::normalizePath($path);

        abort_if($commit === null || $path === null, 404);

        return [$ref, $path, $commit];
    }

    /**
     * Props every repository page needs.
     *
     * @return array<string, mixed>
     */
    public static function shared(Project $project, Repository $repository, ProjectRole $role): array
    {
        return [
            'project' => ['name' => $project->name, 'slug' => $project->slug],
            'repository' => [
                'name' => $repository->name,
                'slug' => $repository->slug,
                'description' => $repository->description,
                'default_branch' => $repository->default_branch,
                'clone_url' => url('/git/'.$project->slug.'/'.$repository->slug.'.git'),
            ],
            'can' => ['write' => $role->canWrite(), 'manage' => $role->canManage()],
        ];
    }
}
