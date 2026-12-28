<?php

namespace App\Models;

use App\Enums\AuditAction;
use App\Enums\Ecosystem;
use App\Services\Audit\AuditLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * A package the registry serves: a private one, published from this server,
 * or the mirror of a public one.
 */
class Package extends Model
{
    public const PRIVATE = 'private';

    public const MIRROR = 'mirror';

    public const ACTIVE = 'active';

    public const REQUESTED = 'requested';

    public const BLOCKED = 'blocked';

    protected $fillable = ['ecosystem', 'name', 'kind', 'status', 'description'];

    protected function casts(): array
    {
        return [
            'ecosystem' => Ecosystem::class,
            'tags' => 'array',
            'gated' => 'boolean',
            'cooldown_days' => 'integer',
            'checked_at' => 'datetime',
            'changed_at' => 'datetime',
            'advisories_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * Other projects that install it, with their members, pipelines and servers.
     *
     * @return BelongsToMany<Project, $this>
     */
    public function sharedWith(): BelongsToMany
    {
        return $this->belongsToMany(Project::class)->withTimestamps();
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
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * @return HasMany<PackageVersion, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(PackageVersion::class);
    }

    /**
     * @return HasMany<PackageAdvisory, $this>
     */
    public function advisories(): HasMany
    {
        return $this->hasMany(PackageAdvisory::class);
    }

    /**
     * @return HasMany<PackageEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(PackageEvent::class);
    }

    public static function named(Ecosystem $ecosystem, string $name): ?self
    {
        return self::where('ecosystem', $ecosystem->value)->where('name', $name)->first();
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->where(fn (Builder $q) => $q
            ->where('kind', self::MIRROR)
            ->orWhereIn('project_id', $user->projects()->select('projects.id'))
            ->orWhereHas('sharedWith', fn (Builder $shared) => $shared->whereIn('projects.id', $user->projects()->select('projects.id'))));
    }

    public function isPrivate(): bool
    {
        return $this->kind === self::PRIVATE;
    }

    public function isMirror(): bool
    {
        return $this->kind === self::MIRROR;
    }

    /**
     * Whether a user may install this package: everybody for a mirror, the
     * members of its project, and of the ones it is shared with, for a private one.
     */
    public function readableBy(User $user): bool
    {
        return $this->isMirror() || $this->project?->roleOf($user) !== null
            || $this->sharedWith()->whereIn('projects.id', $user->projects()->select('projects.id'))->exists();
    }

    /** Whether the pipelines and the servers of a project install it. */
    public function readableIn(Project $project): bool
    {
        return $this->isMirror() || $this->project_id === $project->id || $this->sharedWith()->whereKey($project->id)->exists();
    }

    /**
     * Where the documents and archives of this package are kept. The path is
     * derived from a hash, so no name can ever point outside the directory.
     */
    public function directory(): string
    {
        $hash = sha1($this->name);

        return rtrim((string) config('hub.packages.path'), '/').'/'.$this->ecosystem->value.'/'.substr($hash, 0, 2).'/'.$hash;
    }

    /**
     * Count one download of a version, for the version and for the day.
     */
    public function downloaded(PackageVersion $version): void
    {
        $version->increment('downloads', 1, ['downloaded_at' => now()]);

        $day = ['package_id' => $this->id, 'day' => now()->toDateString()];

        if (DB::table('package_download_days')->where($day)->increment('count') === 0) {
            DB::table('package_download_days')->insertOrIgnore($day + ['count' => 1]);
        }
    }

    /**
     * What the registry answers for this package may have changed.
     */
    public function touchRevision(): void
    {
        $this->increment('revision');
    }

    /**
     * Write a line in the history of the package. The same refusal is written
     * once an hour, however many times a client retries.
     */
    public function record(string $action, ?User $user = null, ?string $version = null, ?string $detail = null): void
    {
        if ($action === PackageEvent::REFUSED) {
            $seen = $this->events()->where('action', $action)->where('version', $version)
                ->where('created_at', '>', now()->subHour())->exists();

            if ($seen) {
                return;
            }
        }

        $event = new PackageEvent(['action' => $action, 'version' => $version, 'detail' => $detail === null ? null : mb_substr($detail, 0, 1000)]);
        $event->package_id = $this->id;
        $event->user_id = $user?->id;
        $event->created_at = now();
        $event->save();

        if ($this->isPrivate() && ($entry = [PackageEvent::PUBLISHED => AuditAction::PackagePublished, PackageEvent::REMOVED => AuditAction::PackageRemoved][$action] ?? null) !== null) {
            app(AuditLog::class)->record($entry, $user, $this->repository ?? $this->project, trim($this->name.' '.$version));
        }
    }
}
