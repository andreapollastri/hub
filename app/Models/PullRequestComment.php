<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A comment on a pull request, or on one of its lines. The first one starts a
 * conversation; the others have it as their thread.
 */
class PullRequestComment extends Model
{
    protected $fillable = ['body', 'path', 'side', 'line', 'commit_sha', 'excerpt'];

    protected function casts(): array
    {
        return ['line' => 'integer', 'excerpt' => 'array', 'resolved_at' => 'datetime', 'edited_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<PullRequest, $this>
     */
    public function pullRequest(): BelongsTo
    {
        return $this->belongsTo(PullRequest::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    /**
     * @return HasMany<PullRequestComment, $this>
     */
    public function answers(): HasMany
    {
        return $this->hasMany(self::class, 'thread_id')->orderBy('id');
    }
}
