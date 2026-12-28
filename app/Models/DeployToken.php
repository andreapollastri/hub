<?php

namespace App\Models;

use App\Enums\AuditAction;
use App\Services\Audit\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A key for a server: it reads one repository over Git and, when it is made
 * for that, installs the packages the code needs: the private ones of its
 * project and the mirrored public ones. Nothing else. It belongs to the repository, not to a person, so a server keeps
 * deploying when whoever set it up leaves the project.
 */
class DeployToken extends Model
{
    public const PREFIX = 'hub_dep_';

    /** The most a repository can have. */
    public const LIMIT = 50;

    protected $fillable = ['name'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
            'packages' => 'boolean',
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
     * Create a token for the repository. The plain value is returned once
     * and only its hash is stored.
     *
     * @return array{0: self, 1: string}
     */
    public static function issue(Repository $repository, ?User $user, string $name, bool $packages = true): array
    {
        $plain = self::PREFIX.Str::random(40);

        $token = new self(['name' => $name]);
        $token->repository_id = $repository->id;
        $token->created_by = $user?->id;
        $token->packages = $packages;
        $token->token_hash = hash('sha256', $plain);
        $token->save();
        app(AuditLog::class)->record(AuditAction::DeployTokenCreated, $user, $repository, $name);

        return [$token, $plain];
    }

    /**
     * Find the token that matches a plain value.
     */
    public static function findUsable(string $plain): ?self
    {
        return str_starts_with($plain, self::PREFIX) ? self::where('token_hash', hash('sha256', $plain))->first() : null;
    }

    public function opens(Repository $repository): bool
    {
        return $this->repository_id === $repository->id;
    }

    public function revoke(User $user): void
    {
        $this->delete();
        app(AuditLog::class)->record(AuditAction::DeployTokenRevoked, $user, $this->repository, $this->name);
    }

    public function touchLastUsed(): void
    {
        if ($this->last_used_at === null || $this->last_used_at->lt(now()->subMinute())) {
            $this->forceFill(['last_used_at' => now()])->save();
        }
    }
}
