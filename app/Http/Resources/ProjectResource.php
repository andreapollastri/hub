<?php

namespace App\Http\Resources;

use App\Enums\ProjectRole;
use App\Models\Project;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A project that came through the person who asks, so that the pivot has
 * their role.
 *
 * @mixin Project
 */
class ProjectResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $role = ProjectRole::from($this->resource->pivot->role);

        return [
            'slug' => $this->slug,
            'name' => $this->name,
            'description' => $this->description,
            'stack' => $this->stack->value,
            'role' => $role->value,
            'can' => ['write' => $role->canWrite(), 'manage' => $role->canManage()],
            'repositories_count' => $this->repositories_count,
            'members_count' => $this->members_count,
            'html_url' => route('projects.show', $this->resource),
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
