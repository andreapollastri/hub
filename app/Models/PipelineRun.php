<?php

namespace App\Models;

use App\Enums\PipelineStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * One execution of a repository's .hub.yml on one commit.
 */
class PipelineRun extends Model
{
    public const TRIGGERS = ['push' => 'Push', 'editor' => 'Web editor', 'manual' => 'Manual', 'rerun' => 'Re-run'];

    protected $fillable = ['trigger', 'ref', 'ref_type', 'commit_sha', 'commit_subject', 'commit_author', 'config', 'error', 'status'];

    protected function casts(): array
    {
        return [
            'status' => PipelineStatus::class,
            'config' => 'array',
            'cancel_requested_at' => 'datetime',
            'heartbeat_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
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
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<PipelineJob, $this>
     */
    public function jobs(): HasMany
    {
        return $this->hasMany(PipelineJob::class)->orderBy('position');
    }

    /**
     * Save a new run with the next number of its repository. Two pushes at the
     * same moment may ask for the same number: the second one tries again.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function start(Repository $repository, ?User $user, array $attributes): self
    {
        for ($attempt = 0; ; $attempt++) {
            $run = new self($attributes);
            $run->repository_id = $repository->id;
            $run->user_id = $user?->id;
            $run->number = (int) self::where('repository_id', $repository->id)->max('number') + 1;

            try {
                $run->save();

                return $run;
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= 5) {
                    throw $e;
                }
            }
        }
    }

    public function isActive(): bool
    {
        return ! $this->status->isFinished();
    }

    /**
     * Seconds from start to end, or to now while it runs.
     */
    public function duration(): ?int
    {
        if ($this->started_at === null) {
            return null;
        }

        return (int) abs(($this->finished_at ?? now())->getTimestamp() - $this->started_at->getTimestamp());
    }
}
