<?php

namespace Tests\Concerns;

use App\Enums\ProjectRole;
use App\Models\Project;
use App\Models\Repository;
use App\Models\User;
use App\Services\Git\GitRepository;
use App\Services\Git\PushRecorder;

/**
 * A repository with a main branch and people of every role, and commits that
 * arrive as a push would.
 */
trait WithBranches
{
    protected Project $project;

    protected Repository $repository;

    protected User $owner;

    protected User $maintainer;

    protected User $developer;

    protected User $reporter;

    protected function setUpBranches(): void
    {
        $this->project = Project::factory()->create(['name' => 'Shop', 'slug' => 'shop']);
        $this->repository = $this->project->repositories()->create(['name' => 'api', 'slug' => 'api']);

        foreach (['owner', 'maintainer', 'developer', 'reporter'] as $role) {
            $this->project->addMember($this->{$role} = User::factory()->create(['name' => ucfirst($role)]), ProjectRole::from($role));
        }

        GitRepository::init($this->repository->storagePath())->commitFile('main', null, 'app.php', "<?php\n\none();\ntwo();\nthree();\n", 'Initial commit', 'Owner', 'owner@example.test');
    }

    /** A commit on a branch, made from another one when it is new, and pushed. */
    protected function commit(string $branch, string $path, string $content, string $message, ?User $by = null, string $from = 'main'): string
    {
        $git = $this->repository->git();
        $by ??= $this->developer;
        $before = $git->refs();
        $parent = $git->branchCommit($branch);
        $commit = $git->commitFile($branch, $parent ?? $git->branchCommit($from), $path, $content, $message, $by->name, $by->email, $parent === null);
        app(PushRecorder::class)->record($this->repository, $by, $before);

        return $commit;
    }

    protected function address(string $path = ''): string
    {
        return '/projects/shop/api'.$path;
    }
}
