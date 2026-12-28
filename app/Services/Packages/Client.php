<?php

namespace App\Services\Packages;

use App\Models\AccessToken;
use App\Models\DeployToken;
use App\Models\Package;
use App\Models\PipelineRun;
use App\Models\Project;
use App\Models\User;

/**
 * Who asks the registry for something: a person with an access token, a
 * server with a deploy token, or a pipeline while it runs. The last two are
 * nobody, and belong to one project.
 */
final readonly class Client
{
    /**
     * @param  User|null  $user  whose name goes in the history of a package
     * @param  list<string>|null  $names  the only packages it gets, when it does not get them all
     */
    private function __construct(
        public string $label,
        public ?User $user,
        public bool $publishes,
        public bool $isPipeline = false,
        private ?Project $project = null,
        private ?array $names = null,
    ) {}

    /** The holder of a token, or null when nothing here opens with it. */
    public static function from(string $plain): ?self
    {
        $token = AccessToken::findUsable($plain) ?? DeployToken::findUsable($plain) ?? PipelineRun::findByToken($plain);

        if ($token instanceof PipelineRun) {
            return new self($token->label(), $token->user, true, true, $token->repository->project);
        }

        if ($token === null || ($token instanceof DeployToken && ! $token->packages)) {
            return null;
        }

        $token->touchLastUsed();

        return $token instanceof DeployToken
            ? new self('The deploy token "'.$token->name.'"', null, false, false, $token->repository->project)
            : new self('The token "'.$token->name.'"', $token->user, $token->access->canPush(), false, null, $token->packages);
    }

    public static function person(User $user): self
    {
        return new self($user->name, $user, true);
    }

    /** Whether it gets packages with this name at all, wherever they come from. */
    public function mayAsk(string $name): bool
    {
        return $this->names === null || Policy::matches($this->names, $name);
    }

    public function reads(Package $package): bool
    {
        if (! $this->mayAsk($package->name)) {
            return false;
        }

        return $this->project === null ? $package->readableBy($this->user) : $package->readableIn($this->project);
    }

    /** Whether it sees a project, and whether it publishes there. */
    public function sees(Project $project): bool
    {
        return $this->project === null ? $project->roleOf($this->user) !== null : $this->project->is($project);
    }

    public function publishesIn(Project $project): bool
    {
        return $this->publishes && ($this->project === null ? (bool) $project->roleOf($this->user)?->canWrite() : $this->project->is($project));
    }
}
