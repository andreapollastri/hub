<?php

namespace App\Models;

use App\Enums\ReviewVerdict;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What somebody thinks of a pull request, on the commit they looked at.
 */
class PullRequestReview extends Model
{
    protected $fillable = ['verdict', 'body', 'commit_sha'];

    protected function casts(): array
    {
        return ['verdict' => ReviewVerdict::class];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<PullRequest, $this>
     */
    public function pullRequest(): BelongsTo
    {
        return $this->belongsTo(PullRequest::class);
    }
}
