<?php

namespace App\Models;

use App\Enums\AuditAction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of the security log. Lines are only added, by
 * App\Services\Audit\AuditLog, and go away with age: nothing in Hub changes
 * one or deletes one by hand.
 */
class AuditEvent extends Model
{
    public const DOORS = ['browser' => 'Browser', 'api' => 'API', 'https' => 'Git over HTTPS', 'ssh' => 'Git over SSH', 'registry' => 'Package registry', 'server' => 'Server'];

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'action' => AuditAction::class,
            'details' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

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

    /**
     * As the pages show it.
     *
     * @return array<string, mixed>
     */
    public function present(): array
    {
        return [
            'id' => $this->id,
            'at' => $this->created_at->timestamp,
            'action' => $this->action->label(),
            'warning' => $this->action->isWarning(),
            'actor' => $this->actor,
            'project' => $this->project === null ? null : ['name' => $this->project->name, 'slug' => $this->project->slug],
            'repository' => $this->repository?->slug,
            // What it was called, for what was deleted since
            'about' => $this->about,
            'subject' => $this->subject,
            'door' => self::DOORS[$this->door] ?? $this->door,
            'ip' => $this->ip,
            'agent' => $this->agent,
        ];
    }
}
