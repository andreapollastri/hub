<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Something a step had to say about the code: a test that failed, or a
 * remark of a check, with the file and the line when they are known.
 */
class PipelineNote extends Model
{
    public const TEST = 'test';

    public const CHECK = 'check';

    public $timestamps = false;

    protected $fillable = ['pipeline_step_id', 'kind', 'level', 'title', 'message', 'path', 'line'];

    /**
     * @return BelongsTo<PipelineStep, $this>
     */
    public function step(): BelongsTo
    {
        return $this->belongsTo(PipelineStep::class, 'pipeline_step_id');
    }

    /**
     * As the pages and the API show it.
     *
     * @return array<string, mixed>
     */
    public function shown(): array
    {
        return $this->only('id', 'kind', 'level', 'title', 'message', 'path', 'line') + ['step' => $this->step->name];
    }
}
