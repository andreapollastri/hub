<?php

namespace App\Models;

use App\Services\Server\HubAdmin;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One backup, one test or one restore: asked for by the pages or by the
 * night, carried out by App\Services\Backups\Worker.
 */
class BackupRun extends Model
{
    public const BACKUP = 'backup';

    public const TEST = 'test';

    public const RESTORE = 'restore';

    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    public const OK = 'ok';

    /** Done, with something that needs a look. */
    public const WARNING = 'warning';

    public const FAILED = 'failed';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'options' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<BackupDestination, $this>
     */
    public function destination(): BelongsTo
    {
        return $this->belongsTo(BackupDestination::class, 'backup_destination_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereIn('status', [self::QUEUED, self::RUNNING]);
    }

    /** A run whose process is gone: the server was restarted in the middle. */
    public function isLost(): bool
    {
        return $this->status === self::RUNNING && ! HubAdmin::processExists($this->pid);
    }

    /** Tell the page how far it is. */
    public function progress(int $done, ?int $total = null, ?string $message = null): void
    {
        $this->forceFill(array_filter(['done' => $done, 'total' => $total, 'message' => $message], fn ($value) => $value !== null))->save();
    }

    /**
     * @return array<string, mixed>
     */
    public function present(): array
    {
        $lost = $this->isLost();

        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'status' => $lost ? self::FAILED : $this->status,
            'destination' => $this->destination?->name,
            'destination_id' => $this->backup_destination_id,
            'snapshot' => $this->snapshot,
            'message' => $lost ? 'Cut short, by a restart of the server perhaps.' : $this->message,
            'done' => $this->done,
            'total' => $this->total,
            'size' => $this->size,
            'uploaded' => $this->uploaded,
            'user' => $this->user?->name,
            'at' => ($this->started_at ?? $this->created_at)?->timestamp,
            'seconds' => $this->started_at !== null && $this->finished_at !== null ? (int) $this->started_at->diffInSeconds($this->finished_at) : null,
        ];
    }
}
