<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * An account that does not exist yet, and the projects it will find. Only
 * the hash of its link is stored.
 */
class Invitation extends Model
{
    public const DAYS = 14;

    protected $fillable = ['email', 'name'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime'];
    }

    /**
     * @return BelongsToMany<Project, $this>
     */
    public function projects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class)->withPivot('role');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    public static function findUsable(string $plain): ?self
    {
        return self::where('token_hash', hash('sha256', $plain))->where('expires_at', '>', now())->first();
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }
}
