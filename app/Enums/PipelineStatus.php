<?php

namespace App\Enums;

/**
 * The state of a pipeline run, of one of its jobs, or of one step of a job.
 *
 * A run is queued, then running, then passed, failed or canceled. Jobs and
 * steps start as pending and may also end skipped, when something before
 * them failed.
 */
enum PipelineStatus: string
{
    case Queued = 'queued';
    case Pending = 'pending';
    case Running = 'running';
    case Passed = 'passed';
    case Failed = 'failed';
    case Canceled = 'canceled';
    case Skipped = 'skipped';

    /**
     * Nothing more will happen to it.
     */
    public function isFinished(): bool
    {
        return in_array($this, [self::Passed, self::Failed, self::Canceled, self::Skipped], true);
    }

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
