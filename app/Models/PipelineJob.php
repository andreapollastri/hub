<?php

namespace App\Models;

use App\Enums\PipelineStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One stage of a run on one PHP version: a fresh container, and the steps
 * of the stage one after the other.
 */
class PipelineJob extends Model
{
    protected $fillable = ['position', 'stage', 'php', 'status'];

    protected function casts(): array
    {
        return [
            'status' => PipelineStatus::class,
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<PipelineRun, $this>
     */
    public function run(): BelongsTo
    {
        return $this->belongsTo(PipelineRun::class, 'pipeline_run_id');
    }

    /**
     * @return HasMany<PipelineStep, $this>
     */
    public function steps(): HasMany
    {
        return $this->hasMany(PipelineStep::class)->orderBy('position');
    }
}
