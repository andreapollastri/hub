<?php

namespace App\Services;

use App\Enums\AuditAction;
use App\Models\Project;
use App\Models\Repository;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Git\GitRepository;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * A new repository in a project: the same one from the browser and from the
 * API. Whoever calls it has already checked the role of the person.
 */
final class RepositoryCreator
{
    public function __construct(private readonly AuditLog $audit) {}

    /**
     * @param  array<string, mixed>  $input  name, description, readme
     */
    public function create(Project $project, User $user, array $input): Repository
    {
        $name = $input['name'] ?? null;
        $input['slug'] = Str::lower(trim(is_string($name) ? $name : ''));

        $data = Validator::make($input, [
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
        ])->validate();

        $repository = $project->repositories()->create([
            'name' => $data['slug'],
            'slug' => $data['slug'],
            'description' => $data['description'] ?? null,
            'default_branch' => 'main',
        ]);

        $git = GitRepository::init($repository->storagePath(), $repository->default_branch);

        if (filter_var($data['readme'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $readme = '# '.$repository->name."\n".($repository->description ? "\n".$repository->description."\n" : '');
            $git->commitFile($repository->default_branch, null, 'README.md', $readme, 'Initial commit', $user->name, $user->email);
            $repository->forceFill(['pushed_at' => now()])->save();
        }

        $this->audit->record(AuditAction::RepositoryCreated, $user, $repository);

        return $repository;
    }
}
