<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Str;

/**
 * A server with Cipi on it, and the token Hub asks for a deploy with.
 *
 * Its name is what .hub.yml says in "target: cipi://name/app", so it does not
 * change once it is given.
 */
class Server extends Model
{
    protected $fillable = ['name', 'url', 'token', 'all_projects'];

    protected $hidden = ['token', 'webhook_secret'];

    protected $attributes = ['tells' => false, 'all_projects' => false];

    protected static function booted(): void
    {
        static::creating(function (self $server) {
            $server->key ??= strtolower((string) Str::ulid());
            $server->webhook_secret ??= Str::random(48);
        });
    }

    protected function casts(): array
    {
        return [
            'token' => 'encrypted', 'webhook_secret' => 'encrypted', 'tells' => 'boolean', 'all_projects' => 'boolean',
            'checked_at' => 'datetime', 'heard_at' => 'datetime',
        ];
    }

    /**
     * The projects that deploy to it, when not all of them do.
     *
     * @return BelongsToMany<Project, $this>
     */
    public function projects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class);
    }

    public function isOpenTo(Project $project): bool
    {
        return $this->all_projects || $this->projects()->whereKey($project->id)->exists();
    }
}
