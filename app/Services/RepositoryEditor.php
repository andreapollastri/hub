<?php

namespace App\Services;

use App\Enums\AuditAction;
use App\Enums\PipelineStatus;
use App\Enums\ProjectRole;
use App\Models\FormerAddress;
use App\Models\Package;
use App\Models\PipelineRun;
use App\Models\Project;
use App\Models\Repository;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Deployments\Environments;
use App\Services\Deployments\Previews;
use App\Services\Packages\Policy;
use App\Services\Packages\Registry;
use App\Services\Pipelines\Schedules;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Renames, moves and deletes a repository. On disk nothing moves: the
 * directory has a name of its own. Whoever calls it has already checked the
 * role of the person.
 */
final class RepositoryEditor
{
    public function __construct(private readonly AuditLog $audit, private readonly Registry $registry, private readonly Schedules $schedules) {}

    /**
     * @param  array<string, mixed>  $input  name, description, default_branch
     */
    public function update(Repository $repository, array $input, User $by): void
    {
        if (array_key_exists('name', $input)) {
            $input['slug'] = Str::lower(trim(is_string($input['name']) ? $input['name'] : ''));
            unset($input['name']);
        }

        $branches = $repository->branches();
        $data = Validator::make($input, [
            'slug' => ['sometimes', 'required', ...RepositoryCreator::slugRules($repository->project, $repository)],
            'description' => ['nullable', 'string', 'max:200'],
            'default_branch' => ['sometimes', 'required', 'string'],
        ], RepositoryCreator::MESSAGES)->after(function ($validator) use ($input, $branches, $repository) {
            if (isset($input['default_branch']) && $input['default_branch'] !== $repository->default_branch && ! in_array($input['default_branch'], $branches, true)) {
                $validator->errors()->add('default_branch', 'This branch does not exist.');
            }
        })->validate();

        $from = $repository->slug;

        if (isset($data['slug'])) {
            $data['name'] = $data['slug'];
        }

        $repository->fill($data);
        $changed = array_diff(array_keys($repository->getDirty()), ['name']);

        if ($changed === []) {
            return;
        }

        if ($repository->isDirty('default_branch')) {
            $repository->git()->setHead($repository->default_branch);
        }

        DB::transaction(function () use ($repository, $from) {
            $repository->save();

            if ($repository->slug !== $from) {
                FormerAddress::forget($repository->project->slug, $repository->slug);
                FormerAddress::keep($repository->project->slug, $from, $repository);
            }
        });

        if (in_array('default_branch', $changed, true)) {
            rescue(fn () => $this->schedules->read($repository));
            rescue(fn () => app(Environments::class)->read($repository));
        }

        $this->audit->record(AuditAction::RepositoryChanged, $by, $repository, implode(', ', array_map(fn (string $field) => match ($field) {
            'slug' => $from.' → '.$repository->slug,
            'default_branch' => 'default branch: '.$repository->default_branch,
            default => $field,
        }, $changed)));
    }

    /**
     * Where a person can bring a repository: where they could create one.
     *
     * @return Collection<int, Project>
     */
    public function targets(User $user, Project $from): Collection
    {
        $projects = $user->isAdmin() ? Project::query() : $user->projects()->wherePivotIn('role', [ProjectRole::Owner->value, ProjectRole::Maintainer->value]);

        return $projects->where('projects.id', '!=', $from->id)->orderBy('name')->get();
    }

    /** To another project: its people, its secrets and its rules count from now on. */
    public function move(Repository $repository, Project $to, User $by): void
    {
        $from = $repository->project;

        if ($to->is($from)) {
            return;
        }

        if ($to->repositories()->where('slug', $repository->slug)->exists()) {
            throw ValidationException::withMessages(['project' => $to->name.' already has a repository called '.$repository->slug.'.']);
        }

        if ($this->activeRuns($repository)->exists()) {
            throw ValidationException::withMessages(['project' => 'A pipeline of this repository is running, with the secrets of '.$from->name.'. Wait for it, or cancel it.']);
        }

        DB::transaction(function () use ($repository, $from, $to) {
            $repository->project()->associate($to)->save();
            Package::where('repository_id', $repository->id)->update(['project_id' => $to->id]);
            FormerAddress::forget($to->slug, $repository->slug);
            FormerAddress::keep($from->slug, $repository->slug, $repository);
        });

        $what = $from->slug.'/'.$repository->slug.' → '.$repository->fullName();
        // In the log of both: the owners of the one it left must see it go
        $this->audit->record(AuditAction::RepositoryMoved, $by, $from, $what);
        $this->audit->record(AuditAction::RepositoryMoved, $by, $repository, $what);
    }

    public function delete(Repository $repository, string $typed, User $by): void
    {
        ProjectEditor::confirm($repository->slug, $typed);
        $this->stopPipelines($repository);
        app(Previews::class)->forget($repository);
        $this->forgetPackages(Package::where('repository_id', $repository->id)->get());
        $this->audit->record(AuditAction::RepositoryDeleted, $by, $repository, $repository->slug);
        $repository->delete();
        $this->removeFiles($repository);
    }

    /** The runner sees it at its next look, and cleans up after itself. */
    public function stopPipelines(Repository $repository): void
    {
        $this->activeRuns($repository)->get()->each->cancel();
    }

    public function removeFiles(Repository $repository): void
    {
        File::deleteDirectory($repository->storagePath());
    }

    /**
     * Private packages go with what they were made from. Their names stay
     * reserved: otherwise the next "composer install" would look for them on
     * the public registry, where anybody can publish one with that name.
     *
     * @param  iterable<Package>  $packages
     */
    public function forgetPackages(iterable $packages): void
    {
        $policy = Policy::current();
        $names = [];

        foreach ($packages as $package) {
            $this->registry->mirror($package->ecosystem)->forget($package);
            $package->delete();

            if (! $policy->isReserved($package->name)) {
                $names[] = $package->name;
            }
        }

        if ($names !== []) {
            $policy->reserved = [...$policy->reserved, ...$names];
            $policy->save();
        }
    }

    /** @return Builder<PipelineRun> */
    private function activeRuns(Repository $repository): Builder
    {
        return PipelineRun::where('repository_id', $repository->id)->whereIn('status', [PipelineStatus::Queued->value, PipelineStatus::Running->value]);
    }
}
