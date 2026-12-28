<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A place the code of a repository runs in: what the deploy section of
 * .hub.yml says about it, and what is there now.
 *
 * The file is the one of the default branch: a branch cannot give itself the
 * right to go to production.
 */
class Environment extends Model
{
    /** The branches Hub moves by itself, one for each environment: Cipi deploys the last commit of a branch. */
    public const BRANCHES = 'hub/';

    protected $fillable = ['name', 'position', 'settings'];

    protected $attributes = ['always_ask' => false, 'position' => 0];

    protected function casts(): array
    {
        return [
            'settings' => 'array', 'app' => 'array', 'always_ask' => 'boolean', 'paused_at' => 'datetime',
            'checked_at' => 'datetime', 'live_at' => 'datetime', 'gone_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Repository, $this>
     */
    public function repository(): BelongsTo
    {
        return $this->belongsTo(Repository::class);
    }

    /**
     * @return HasMany<Deployment, $this>
     */
    public function deployments(): HasMany
    {
        return $this->hasMany(Deployment::class);
    }

    /**
     * @return HasMany<Preview, $this>
     */
    public function previews(): HasMany
    {
        return $this->hasMany(Preview::class);
    }

    /**
     * @return BelongsTo<Deployment, $this>
     */
    public function live(): BelongsTo
    {
        return $this->belongsTo(Deployment::class, 'live_deployment_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function pausedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paused_by');
    }

    /** One application for each pull request, instead of one for all. */
    public function isForPulls(): bool
    {
        return (bool) $this->settings['pulls'];
    }

    public function asksFirst(): bool
    {
        return $this->always_ask || $this->settings['approval'];
    }

    /** Whether a branch or a tag goes here by itself. */
    public function takes(string $type, string $ref): bool
    {
        $patterns = $type === 'tag' ? $this->settings['tags'] : ($this->settings['branches'] ?? [$this->repository->default_branch]);

        // As the rules of the branches do: * takes slashes too
        return collect($patterns)->contains(fn (string $pattern) => preg_match('~^'.str_replace('\*', '.*', preg_quote($pattern, '~')).'$~sD', $ref) === 1);
    }

    public function branch(?PullRequest $pull = null): string
    {
        return self::BRANCHES.($pull === null ? $this->name : 'pull-'.$pull->number);
    }

    public function server(): ?Server
    {
        return Server::firstWhere('name', $this->settings['server']);
    }

    /** "main", "main and tags v*", for a person. */
    public function comesFrom(): string
    {
        $branches = $this->settings['branches'] ?? [$this->repository->default_branch];

        return match (true) {
            $this->isForPulls() => 'Every open pull request',
            $branches === [] && $this->settings['tags'] === [] => 'By hand',
            default => collect([
                $branches === [] ? null : implode(', ', $branches),
                $this->settings['tags'] === [] ? null : 'tags '.implode(', ', $this->settings['tags']),
            ])->filter()->implode(' and '),
        };
    }
}
