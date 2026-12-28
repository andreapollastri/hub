<?php

namespace App\Models;

use App\Enums\TokenAccess;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class AccessToken extends Model
{
    public const PREFIX = 'hub_pat_';

    protected $fillable = ['name', 'expires_at'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
            'expires_at' => 'datetime',
            'access' => TokenAccess::class,
            'packages' => 'array',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The one project this token opens, or null for all the ones of its owner.
     *
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * Create a token for the user. The plain value is returned once and
     * only its hash is stored.
     *
     * @param  list<string>|null  $packages  the only packages it installs: exact names, or names with "*"
     * @return array{0: self, 1: string}
     */
    public static function issue(User $user, string $name, ?Carbon $expiresAt = null, TokenAccess $access = TokenAccess::Git, ?Project $project = null, ?array $packages = null): array
    {
        $plain = self::PREFIX.Str::random(40);

        $token = new self(['name' => $name, 'expires_at' => $expiresAt]);
        $token->user_id = $user->id;
        $token->access = $access;
        $token->project_id = $project?->id;
        $token->packages = $packages ?: null;
        $token->token_hash = hash('sha256', $plain);
        $token->save();

        return [$token, $plain];
    }

    /**
     * Find the usable token that matches a plain value.
     */
    public static function findUsable(string $plain): ?self
    {
        if (! str_starts_with($plain, self::PREFIX)) {
            return null;
        }

        $token = self::where('token_hash', hash('sha256', $plain))->first();

        if ($token === null || ($token->expires_at !== null && $token->expires_at->isPast()) || $token->user->isSuspended()) {
            return null;
        }

        // From here on the person is somebody who is in that project only
        $token->user->onlyProject = $token->project_id;
        $token->user->everydayToken = $token->access->isEveryday();

        return $token;
    }

    /**
     * Remember that the token was used. Once a minute is enough to find the
     * ones nobody uses, and a clone makes several requests.
     */
    public function touchLastUsed(): void
    {
        if ($this->last_used_at === null || $this->last_used_at->lt(now()->subMinute())) {
            $this->forceFill(['last_used_at' => now()])->save();
            $this->user->touchLastActive();
        }
    }
}
