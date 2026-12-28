<?php

namespace App\Models;

use App\Enums\DeploymentKind;
use App\Enums\DeploymentStatus;
use App\Services\Pipelines\LogBuffer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * One commit on its way to an environment, or back from it.
 *
 * It keeps the settings it started with: what was approved is what runs, also
 * when .hub.yml changes in the meantime.
 */
class Deployment extends Model
{
    /** Kept for each step: the end is what says why something failed. */
    private const LOG_BYTES = 60000;

    protected $fillable = ['pull_request_id', 'pipeline_run_id', 'kind', 'status', 'trigger', 'commit_sha', 'commit_subject', 'ref', 'user_id', 'settings', 'app', 'url'];

    protected function casts(): array
    {
        return [
            'kind' => DeploymentKind::class, 'status' => DeploymentStatus::class, 'number' => 'integer', 'settings' => 'array', 'steps' => 'array', 'log' => 'array',
            'decided_at' => 'datetime', 'advanced_at' => 'datetime', 'started_at' => 'datetime', 'finished_at' => 'datetime',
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
     * @return BelongsTo<Environment, $this>
     */
    public function environment(): BelongsTo
    {
        return $this->belongsTo(Environment::class);
    }

    /**
     * @return BelongsTo<PullRequest, $this>
     */
    public function pullRequest(): BelongsTo
    {
        return $this->belongsTo(PullRequest::class);
    }

    /**
     * @return BelongsTo<PipelineRun, $this>
     */
    public function run(): BelongsTo
    {
        return $this->belongsTo(PipelineRun::class, 'pipeline_run_id');
    }

    /**
     * Who asked for it, or whose push started it.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Who approved it, or said no.
     *
     * @return BelongsTo<User, $this>
     */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /**
     * Save a new one with the next number of its repository.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function start(Environment $environment, array $attributes): self
    {
        for ($attempt = 0; ; $attempt++) {
            $deployment = new self($attributes + ['settings' => $environment->settings]);
            $deployment->environment()->associate($environment);
            $deployment->repository()->associate($environment->repository);
            $deployment->number = (int) self::where('repository_id', $environment->repository_id)->max('number') + 1;

            try {
                $deployment->save();

                return $deployment;
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= 5) {
                    throw $e;
                }
            }
        }
    }

    /**
     * What happened, one line for each thing, in the order it happened.
     *
     * @param  'running'|'done'|'failed'|'skipped'  $state
     */
    public function step(string $key, string $label, string $state, ?string $text = null): void
    {
        $steps = collect($this->steps ?? []);
        $known = $steps->search(fn (array $step) => $step['key'] === $key);
        $step = ['key' => $key, 'label' => $label, 'state' => $state, 'text' => $text, 'at' => $known === false ? now()->getTimestamp() : $steps[$known]['at'], 'until' => $state === 'running' ? null : now()->getTimestamp()];

        $this->steps = ($known === false ? $steps->push($step) : $steps->replace([$known => $step]))->values()->all();
    }

    /**
     * Keep what the server printed for a step, without the values that are secret.
     *
     * @param  list<string>  $secrets
     */
    public function keepLog(string $key, string $output, array $secrets): void
    {
        // The colours of a terminal say nothing on a page
        $output = trim(mb_scrub((string) preg_replace('/\e\[[0-9;?]*[A-Za-z]/', '', $output)));

        foreach (collect($secrets)->filter(fn (string $value) => strlen($value) >= 4)->sortByDesc(fn (string $value) => strlen($value)) as $secret) {
            $output = str_replace($secret, LogBuffer::MASK, $output);
        }

        if (strlen($output) > self::LOG_BYTES) {
            $output = "[…]\n".mb_scrub(substr($output, -self::LOG_BYTES));
        }

        $this->log = array_merge($this->log ?? [], [$key => $output]);
    }

    public function duration(): ?int
    {
        return $this->started_at === null ? null : (int) $this->started_at->diffInSeconds($this->finished_at ?? now());
    }

    public function url(): string
    {
        return url('/projects/'.$this->repository->fullName().'/deployments/'.$this->number);
    }
}
