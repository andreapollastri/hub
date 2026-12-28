<?php

namespace App\Services;

use App\Enums\AuditAction;
use App\Enums\ProjectStack;
use App\Models\FormerAddress;
use App\Models\Project;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Deployments\Previews;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Changes a project, or takes it away with everything in it. Whoever calls
 * it has already checked that the person is an owner or an administrator.
 */
final class ProjectEditor
{
    public function __construct(private readonly AuditLog $audit, private readonly RepositoryEditor $repositories) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(Project $project): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:80'],
            'slug' => ['sometimes', 'required', 'string', 'max:80', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/', Rule::unique('projects', 'slug')->ignore($project->id)],
            'description' => ['nullable', 'string', 'max:200'],
            'stack' => ['sometimes', 'required', Rule::enum(ProjectStack::class)],
        ];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'slug.regex' => 'Use lowercase letters, digits and single dashes.',
            'slug.unique' => 'Another project has this address.',
        ];
    }

    /**
     * @param  array<string, mixed>  $data  what rules() let through
     */
    public function update(Project $project, array $data, User $by): void
    {
        $from = $project->slug;
        $project->fill($data);
        $changed = array_keys($project->getDirty());

        if ($changed === []) {
            return;
        }

        DB::transaction(function () use ($project, $from) {
            $project->save();

            if ($project->slug !== $from) {
                FormerAddress::forget($project->slug);
                FormerAddress::keep($from, '', $project);
            }
        });

        $this->audit->record(AuditAction::ProjectChanged, $by, $project, $project->slug === $from
            ? implode(', ', array_map(fn (string $field) => $field === 'slug' ? 'address' : $field, $changed))
            : $from.' → '.$project->slug);
    }

    /** With its repositories, their pipelines and its private packages. */
    public function delete(Project $project, string $typed, User $by): void
    {
        self::confirm($project->slug, $typed);
        $repositories = $project->repositories()->get()->each->setRelation('project', $project);
        $this->repositories->forgetPackages($project->packages()->get());

        foreach ($repositories as $repository) {
            $this->repositories->stopPipelines($repository);
            app(Previews::class)->forget($repository);
        }

        // Written before, while the project has an id for the line to point to
        $this->audit->record(AuditAction::ProjectDeleted, $by, $project, $project->name.($repositories->isEmpty() ? '' : ', with '.$repositories->pluck('slug')->implode(', ')));
        $project->delete();
        $repositories->each(fn ($repository) => $this->repositories->removeFiles($repository));
    }

    /** The person writes the name of what goes away: a click is too easy. */
    public static function confirm(string $name, string $typed): void
    {
        if (Str::lower(trim($typed)) !== Str::lower($name)) {
            throw ValidationException::withMessages(['confirmation' => 'Write '.$name.' to confirm.']);
        }
    }
}
