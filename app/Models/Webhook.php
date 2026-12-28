<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An address Hub calls when a branch or a tag of the repository moves. The
 * secret signs what is sent; like the secrets of a pipeline it is encrypted
 * and never sent back.
 */
class Webhook extends Model
{
    /** The most a repository can have. */
    public const LIMIT = 20;

    protected $fillable = ['url', 'secret'];

    protected $hidden = ['secret'];

    protected function casts(): array
    {
        return [
            'secret' => 'encrypted',
            'delivered_at' => 'datetime',
            'status' => 'integer',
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
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * How the last delivery went, or null when there was none.
     */
    public function delivered(): ?bool
    {
        return $this->delivered_at === null ? null : $this->error === null && $this->status >= 200 && $this->status < 300;
    }
}
