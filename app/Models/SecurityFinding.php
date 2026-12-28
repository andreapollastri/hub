<?php

namespace App\Models;

use App\Enums\DismissReason;
use App\Enums\FindingKind;
use App\Enums\FindingState;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A problem of security of a repository, from the first time it is seen in
 * the default branch until it is fixed or somebody says it does not count.
 */
class SecurityFinding extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'kind' => FindingKind::class, 'state' => FindingState::class, 'reason' => DismissReason::class, 'details' => 'array',
            'decided_at' => 'datetime', 'seen_at' => 'datetime', 'gone_at' => 'datetime', 'fixed_at' => 'datetime',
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
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
