<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What Hub found in the files of one commit.
 *
 * @property list<array{fingerprint: string, kind: string, rule: string, severity: string, title: string, path: string, line: int|null, excerpt: string|null, details: array<string, mixed>|null}>|null $findings
 */
class SecurityScan extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['findings' => 'array', 'created_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<Repository, $this>
     */
    public function repository(): BelongsTo
    {
        return $this->belongsTo(Repository::class);
    }

    /** It is over, and it says something. */
    public function isGood(): bool
    {
        return $this->finished_at !== null && $this->error === null;
    }
}
