<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of the history of the registry: who asked for a package, what was
 * refused and why, who approved or blocked a version, who changed the rules.
 */
class PackageEvent extends Model
{
    public const MIRRORED = 'mirrored';

    public const REQUESTED = 'requested';

    public const REFUSED = 'refused';

    public const FLAGGED = 'flagged';

    public const RETAGGED = 'retagged';

    public const APPROVED = 'approved';

    public const BLOCKED = 'blocked';

    public const CLEARED = 'cleared';

    public const COOLDOWN = 'cooldown';

    public const PUBLISHED = 'published';

    public const REMOVED = 'removed';

    public const RELEASED = 'released';

    public const GATED = 'gated';

    public const SHARED = 'shared';

    public const RULES = 'rules';

    public $timestamps = false;

    protected $fillable = ['action', 'version', 'detail'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Package, $this>
     */
    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }
}
