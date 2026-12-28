<?php

namespace App\Models;

use App\Enums\PipelineStatus;
use App\Events\PipelineFinished;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/**
 * One execution of a repository's .hub.yml on one commit.
 */
class PipelineRun extends Model
{
    public const TRIGGERS = ['push' => 'Push', 'editor' => 'Web editor', 'manual' => 'Manual', 'rerun' => 'Re-run', 'schedule' => 'Schedule'];

    public const TOKEN_PREFIX = 'hub_run_';

    /** The steps of the jobs as every list wants them: a log can be megabytes. */
    public const STEPS_WITHOUT_LOGS = 'steps:id,pipeline_job_id,position,name,command,status,exit_code,tests,started_at,finished_at';

    protected $fillable = ['trigger', 'ref', 'ref_type', 'commit_sha', 'commit_subject', 'commit_author', 'config', 'error', 'status'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'status' => PipelineStatus::class,
            'config' => 'array',
            'warnings' => 'array',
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
     * @return HasMany<PipelineArtifact, $this>
     */
    public function artifacts(): HasMany
    {
        return $this->hasMany(PipelineArtifact::class)->where('expires_at', '>', now())->orderBy('id');
    }

    /**
     * What its tests and its checks said about the code.
     *
     * @return HasMany<PipelineNote, $this>
     */
    public function notes(): HasMany
    {
        return $this->hasMany(PipelineNote::class)->orderBy('id');
    }

    /** Something that went wrong without failing the run. */
    public function warn(string $warning): void
    {
        $this->warnings = [...($this->warnings ?? []), $warning];
    }

    /** Nothing more happens to it: whoever waits for that hears of it. */
    public function finish(PipelineStatus $status): void
    {
        $this->forceFill(['status' => $status, 'finished_at' => now(), 'heartbeat_at' => now(), 'token_hash' => null])->save();
        rescue(fn () => PipelineFinished::dispatch($this));
    }

    /**
     * A token for the time the run lasts: its steps read the repositories of
     * the project with it, and install and publish its packages. The hash goes
     * away when the run ends.
     */
    public function issueToken(): string
    {
        $plain = self::TOKEN_PREFIX.Str::random(40);
        $this->forceFill(['token_hash' => hash('sha256', $plain)])->save();

        return $plain;
    }

    public static function findByToken(string $plain): ?self
    {
        return str_starts_with($plain, self::TOKEN_PREFIX)
            ? self::where('token_hash', hash('sha256', $plain))->where('status', PipelineStatus::Running->value)->first()
            : null;
    }

    /** Whether its token reads a repository: the ones of its project. */
    public function opens(Repository $repository): bool
    {
        return $this->repository->project_id === $repository->project_id;
    }

    public function label(): string
    {
        return 'Pipeline #'.$this->number.' of '.$this->repository->fullName();
    }

    /**
     * How the tests of all its steps went, together. Null when none left a report.
     *
     * @return array{total: int, failed: int, skipped: int, seconds: float}|null
     */
    public function tests(): ?array
    {
        $tests = $this->jobs->flatMap(fn (PipelineJob $job) => $job->steps)->pluck('tests')->filter();

        return $tests->isEmpty() ? null : [
            'total' => $tests->sum('total'), 'failed' => $tests->sum('failed'), 'skipped' => $tests->sum('skipped'), 'seconds' => round($tests->sum('seconds'), 3),
        ];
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

    /**
     * A queued run is canceled at once. A running one is asked to stop: the
     * runner kills the step it is on and marks the rest.
     */
    public function cancel(): void
    {
        $canceled = self::whereKey($this->id)->where('status', PipelineStatus::Queued->value)
            ->update(['status' => PipelineStatus::Canceled->value, 'finished_at' => now(), 'cancel_requested_at' => now()]);

        if ($canceled === 1) {
            foreach ($this->jobs as $job) {
                $job->steps()->update(['status' => PipelineStatus::Canceled->value]);
                $job->forceFill(['status' => PipelineStatus::Canceled])->save();
            }

            rescue(fn () => PipelineFinished::dispatch($this->refresh()));
        } else {
            self::whereKey($this->id)->where('status', PipelineStatus::Running->value)->whereNull('cancel_requested_at')
                ->update(['cancel_requested_at' => now()]);
        }
    }

    /** Asked to stop, and still on the step it was running. */
    public function isCanceling(): bool
    {
        return $this->status === PipelineStatus::Running && $this->cancel_requested_at !== null;
    }

    /** A step of one of its jobs, or a 404. */
    public function step(int $id): PipelineStep
    {
        return PipelineStep::whereKey($id)->whereIn('pipeline_job_id', $this->jobs()->select('id'))->firstOrFail();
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
