<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A copy of a repository on GitHub, or on another Git host, that follows the
 * one here. The token that writes there is encrypted and never sent back.
 */
class GitMirror extends Model
{
    /** Without an answer after this long, the worker has lost it. */
    private const PATIENCE = 30;

    protected $fillable = ['url', 'token', 'branches', 'tags'];

    protected $hidden = ['token'];

    protected $attributes = ['tags' => true, 'failures' => 0];

    protected function casts(): array
    {
        return [
            'token' => 'encrypted', 'branches' => 'array', 'tags' => 'boolean', 'refs' => 'array', 'stuck' => 'array', 'failures' => 'integer',
            'asked_at' => 'datetime', 'tried_at' => 'datetime', 'synced_at' => 'datetime', 'retry_at' => 'datetime', 'told_at' => 'datetime',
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
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Whether a branch or a tag is copied, by its full name. */
    public function wants(string $ref): bool
    {
        if (str_starts_with($ref, 'refs/tags/')) {
            return $this->tags;
        }

        $branch = substr($ref, strlen('refs/heads/'));

        return $this->branches === null || array_filter($this->branches, fn (string $pattern) => (new BranchRule(['pattern' => $pattern]))->covers($branch)) !== [];
    }

    /** @return 'working'|'failed'|'stuck'|'fine'|'new' */
    public function state(): string
    {
        return match (true) {
            $this->asked_at?->isAfter(now()->subMinutes(self::PATIENCE)) => 'working',
            $this->error !== null => 'failed',
            ($this->stuck ?? []) !== [] => 'stuck',
            $this->synced_at !== null => 'fine',
            default => 'new',
        };
    }

    /** "github.com/acme/shop-api": where it is, for people. */
    public function place(): string
    {
        return (string) preg_replace('~^https?://|\.git$~', '', $this->url);
    }

    public function isOnGitHub(): bool
    {
        return parse_url($this->url, PHP_URL_HOST) === 'github.com';
    }
}
