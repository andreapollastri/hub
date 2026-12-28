<?php

namespace App\Models;

use Cron\CronExpression;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A pipeline that runs by the clock, as the .hub.yml of the default branch asks.
 */
class PipelineSchedule extends Model
{
    protected $fillable = ['cron', 'timezone', 'branch'];

    protected function casts(): array
    {
        return ['next_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<Repository, $this>
     */
    public function repository(): BelongsTo
    {
        return $this->belongsTo(Repository::class);
    }

    /**
     * @return BelongsTo<PipelineRun, $this>
     */
    public function lastRun(): BelongsTo
    {
        return $this->belongsTo(PipelineRun::class, 'last_run_id');
    }

    public function next(): Carbon
    {
        return Carbon::instance((new CronExpression($this->cron))->getNextRunDate(now(), 0, false, $this->timezone))->setTimezone('UTC');
    }
}
