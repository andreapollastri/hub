<?php

namespace App\Models;

use App\Enums\PipelineStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One command of a job, with what it printed.
 */
class PipelineStep extends Model
{
    protected $fillable = ['position', 'name', 'command', 'report', 'status'];

    protected function casts(): array
    {
        return [
            'status' => PipelineStatus::class,
            'tests' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<PipelineJob, $this>
     */
    public function job(): BelongsTo
    {
        return $this->belongsTo(PipelineJob::class, 'pipeline_job_id');
    }
}
