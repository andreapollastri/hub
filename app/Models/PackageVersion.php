<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PackageVersion extends Model
{
    public const APPROVED = 'approved';

    public const BLOCKED = 'blocked';

    protected $fillable = ['version', 'reference', 'metadata', 'released_at'];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'held' => 'boolean',
            'released_at' => 'datetime',
            'scanned_at' => 'datetime',
            'decided_at' => 'datetime',
            'downloaded_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Package, $this>
     */
    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }

    /**
     * @return HasMany<PackageFinding, $this>
     */
    public function findings(): HasMany
    {
        return $this->hasMany(PackageFinding::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /**
     * The archive on disk, or null when this version was never stored.
     */
    public function archivePath(): ?string
    {
        if ($this->archive === null) {
            return null;
        }

        $path = $this->package->directory().'/archives/'.$this->archive;

        return is_file($path) ? $path : null;
    }
}
