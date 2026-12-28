<?php

namespace App\Models;

use App\Enums\PullRequestStatus;
use App\Events\PullRequestChanged;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * The commits of one branch, proposed for another.
 */
class PullRequest extends Model
{
    protected $fillable = ['title', 'description', 'source', 'target', 'draft', 'head_sha', 'base_sha'];

    protected $attributes = ['status' => 'open', 'draft' => false];

    protected function casts(): array
    {
        return ['status' => PullRequestStatus::class, 'draft' => 'boolean', 'number' => 'integer', 'finished_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<Repository, $this>
     */
    public function repository(): BelongsTo
    {
        return $this->belongsTo(Repository::class);
    }

    /**
     * Who opened it, or null when the account is gone.
     *
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function finishedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'finished_by');
    }

    /**
     * @return HasMany<PullRequestReview, $this>
     */
    public function reviews(): HasMany
    {
        return $this->hasMany(PullRequestReview::class)->orderBy('id');
    }

    /**
     * @return HasMany<PullRequestComment, $this>
     */
    public function comments(): HasMany
    {
        return $this->hasMany(PullRequestComment::class)->orderBy('id');
    }

    /**
     * @return HasMany<PullRequestEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(PullRequestEvent::class)->orderBy('id');
    }

    /**
     * Who was asked to look at it.
     *
     * @return BelongsToMany<User, $this>
     */
    public function reviewers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'pull_request_reviewer')->orderBy('name');
    }

    /**
     * Save a new one with the next number of its repository.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function start(Repository $repository, User $author, array $attributes): self
    {
        for ($attempt = 0; ; $attempt++) {
            $pull = new self($attributes);
            $pull->setRelation('repository', $repository);
            $pull->repository_id = $repository->id;
            $pull->user_id = $author->id;
            $pull->number = (int) self::where('repository_id', $repository->id)->max('number') + 1;

            try {
                $pull->save();

                return $pull;
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= 5) {
                    throw $e;
                }
            }
        }
    }

    public function isOpen(): bool
    {
        return $this->status === PullRequestStatus::Open;
    }

    /** The last pipeline of the commit it is on now. */
    public function pipeline(): ?PipelineRun
    {
        return PipelineRun::where('repository_id', $this->repository_id)->where('commit_sha', $this->head_sha)->latest('id')->first();
    }

    public function note(string $type, ?User $by, array $details = []): PullRequestEvent
    {
        $event = $this->events()->make(['type' => $type, 'details' => $details === [] ? null : $details]);
        $event->forceFill(['user_id' => $by?->id, 'created_at' => now()])->save();
        rescue(fn () => PullRequestChanged::dispatch($this, $type, $by, $details));

        return $event;
    }

    public function url(): string
    {
        return url('/projects/'.$this->repository->fullName().'/pulls/'.$this->number);
    }
}
