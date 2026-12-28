<?php

namespace App\Services\Audit;

use App\Enums\AuditAction;
use App\Enums\ProjectRole;
use App\Models\AuditEvent;
use App\Models\Project;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * The lines of the security log of a project, for its owners: the newest
 * first, all of them or the ones of an action and of a person.
 */
final class AuditLines
{
    /**
     * @param  array<string, mixed>  $input  action, person
     * @return array{0: Builder<AuditEvent>, 1: array{action: string, person: string}}
     */
    public static function of(Project $project, ProjectRole $role, array $input): array
    {
        abort_unless($role === ProjectRole::Owner, 403);

        $data = Validator::make($input, ['action' => ['nullable', Rule::enum(AuditAction::class)], 'person' => ['nullable', 'integer']])->validate();
        $query = AuditEvent::where('project_id', $project->id)
            ->when($data['action'] ?? null, fn (Builder $events, string $action) => $events->where('action', $action))
            ->when($data['person'] ?? null, fn (Builder $events, string $person) => $events->where('user_id', $person))
            ->with(['project:id,name,slug', 'repository:id,slug'])
            ->latest('id');

        return [$query, ['action' => $data['action'] ?? '', 'person' => (string) ($data['person'] ?? '')]];
    }
}
