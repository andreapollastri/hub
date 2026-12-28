<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A name a project or a repository had. Clones, bookmarks and webhooks go on
 * working with it until somebody gives the same name to something else.
 */
class FormerAddress extends Model
{
    protected $fillable = ['project_slug', 'repository_slug', 'project_id', 'repository_id'];

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return BelongsTo<Repository, $this>
     */
    public function repository(): BelongsTo
    {
        return $this->belongsTo(Repository::class);
    }

    public static function keep(string $project, string $repository, Project|Repository $now): void
    {
        self::updateOrCreate(['project_slug' => $project, 'repository_slug' => $repository], [
            'project_id' => $now instanceof Project ? $now->id : null,
            'repository_id' => $now instanceof Repository ? $now->id : null,
        ]);
    }

    /** The name is in use again: it means what has it now. */
    public static function forget(string $project, string $repository = ''): void
    {
        self::where(['project_slug' => $project, 'repository_slug' => $repository])->delete();
    }

    public static function findProject(string $slug): ?Project
    {
        return Project::firstWhere('slug', $slug) ?? self::where(['project_slug' => $slug, 'repository_slug' => ''])->first()?->project;
    }

    /**
     * The repository an address means, with its project, whatever either of
     * them was called when the address was written down.
     */
    public static function findRepository(string $projectSlug, string $slug): ?Repository
    {
        $project = self::findProject($projectSlug);
        $repository = $project?->repositories()->where('slug', $slug)->first();

        if ($repository !== null) {
            return $repository->setRelation('project', $project);
        }

        $names = $project === null ? [] : [$project->slug, ...self::where('project_id', $project->id)->pluck('project_slug')];

        // The very same address first, then the other names of its project
        return self::whereIn('project_slug', [$projectSlug, ...$names])->where('repository_slug', $slug)
            ->orderByRaw('case when project_slug = ? then 0 else 1 end', [$projectSlug])->first()?->repository;
    }
}
