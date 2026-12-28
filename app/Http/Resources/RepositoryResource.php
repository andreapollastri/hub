<?php

namespace App\Http\Resources;

use App\Enums\ProjectRole;
use App\Models\Repository;
use App\Services\Ssh\SshAccess;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A repository whose project came through the person who asks, so that the
 * pivot has their role.
 *
 * @mixin Repository
 */
class RepositoryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // An administrator looks after repositories they cannot read
        $role = isset($this->project->pivot) ? ProjectRole::from($this->project->pivot->role) : null;

        return [
            'full_name' => $this->fullName(),
            'name' => $this->slug,
            'project' => $this->project->slug,
            'description' => $this->description,
            'default_branch' => $this->default_branch,
            'role' => $role?->value,
            'can' => ['write' => (bool) $role?->canWrite(), 'manage' => (bool) $role?->canManage()],
            'clone_url' => $this->cloneUrl(),
            'ssh_url' => SshAccess::cloneUrl($this->resource),
            'html_url' => $this->htmlUrl(),
            'pushed_at' => $this->pushed_at?->toIso8601ZuluString(),
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
