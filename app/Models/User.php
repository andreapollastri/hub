<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\NoticeTopic;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\PasskeyAuthenticatable;

class User extends Authenticatable implements PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, PasskeyAuthenticatable;

    /**
     * The one project this person reaches in this request, when they came with
     * an access token that opens no other. It is not stored.
     */
    public ?int $onlyProject = null;

    /**
     * Whether they came with an access token for everyday work. With it an
     * administrator is a person like the others. It is not stored.
     */
    public bool $everydayToken = false;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'two_factor_confirmed_at',
        'two_factor_last_used',
        'suspended_at',
        'last_active_at',
        'notices',
        'has_password',
    ];

    /** @var array<string, mixed> */
    protected $attributes = ['has_password' => true];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'array',
            'two_factor_confirmed_at' => 'datetime',
            'is_admin' => 'boolean',
            'suspended_at' => 'datetime',
            'last_active_at' => 'datetime',
            'notices' => 'array',
            'has_password' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // Whichever way it was chosen: in the settings, with a link, from the server
        static::updating(function (User $user) {
            if ($user->isDirty('password')) {
                $user->has_password = true;
            }
        });
    }

    /** Whether a code is asked after the password. */
    public function hasTwoFactor(): bool
    {
        return $this->two_factor_confirmed_at !== null;
    }

    /** Whether they can sign in with more than a password: a second factor, or a passkey. */
    public function hasStrongSignIn(): bool
    {
        return $this->hasTwoFactor() || $this->hasPasskeysEnabled();
    }

    /**
     * Administrators change what belongs to the whole server, such as the
     * rules of the package registry. The first account is one.
     */
    public function isAdmin(): bool
    {
        return $this->is_admin && $this->onlyProject === null && ! $this->everydayToken;
    }

    /** An account that stays, and opens nothing: no page, no token, no key. */
    public function isSuspended(): bool
    {
        return $this->suspended_at !== null;
    }

    /** Whether they want an email about something, in general or when it happens in this project. */
    public function hearsOf(NoticeTopic $topic, ?Project $project = null): bool
    {
        $quiet = $project !== null && $topic !== NoticeTopic::Membership && in_array($project->id, $this->notices['muted'] ?? [], true);

        return ! $quiet && ($this->notices['topics'][$topic->value] ?? $topic->isOnByDefault());
    }

    /** Remember that the person was here, every five minutes at most. */
    public function touchLastActive(): void
    {
        if ($this->last_active_at === null || $this->last_active_at->lt(now()->subMinutes(5))) {
            self::withoutTimestamps(fn () => $this->forceFill(['last_active_at' => now()])->saveQuietly());
        }
    }

    /**
     * Projects this user is a member of. The pivot carries their role.
     *
     * @return BelongsToMany<Project, $this>
     */
    public function projects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class)->withPivot('role')->withTimestamps()
            ->when($this->onlyProject !== null, fn ($query) => $query->where('projects.id', $this->onlyProject));
    }

    /**
     * @return HasMany<AccessToken, $this>
     */
    public function accessTokens(): HasMany
    {
        return $this->hasMany(AccessToken::class);
    }

    /**
     * @return HasMany<SshKey, $this>
     */
    public function sshKeys(): HasMany
    {
        return $this->hasMany(SshKey::class);
    }

    /**
     * Who they are for the providers they signed in with.
     *
     * @return HasMany<SsoIdentity, $this>
     */
    public function ssoIdentities(): HasMany
    {
        return $this->hasMany(SsoIdentity::class);
    }
}
