<?php

namespace App\Models;

use App\Enums\SsoRole;
use App\Services\Sso\SsoSettings;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * An OpenID Connect provider people can sign in with.
 *
 * @property list<string>|null $allowed_domains
 * @property list<array{value: string, role: string}>|null $role_map
 */
class SsoProvider extends Model
{
    protected $fillable = [
        'slug', 'name', 'preset', 'issuer', 'client_id', 'client_secret', 'scopes', 'email_claim', 'enabled',
        'trust_email', 'create_users', 'allowed_domains', 'default_role', 'role_claim', 'role_map', 'sync_roles',
        'requires_second_factor', 'logout_at_provider',
    ];

    protected $hidden = ['client_secret'];

    protected $attributes = [
        'preset' => 'custom',
        'scopes' => 'openid profile email',
        'email_claim' => 'email',
        'enabled' => true,
        'trust_email' => false,
        'create_users' => false,
        'sync_roles' => false,
        'requires_second_factor' => false,
        'logout_at_provider' => false,
    ];

    /** The secret of the provider in .env. It never reaches the database. */
    private ?string $environmentSecret = null;

    protected function casts(): array
    {
        return [
            'client_secret' => 'encrypted',
            'enabled' => 'boolean',
            'trust_email' => 'boolean',
            'create_users' => 'boolean',
            'allowed_domains' => 'array',
            'role_map' => 'array',
            'sync_roles' => 'boolean',
            'requires_second_factor' => 'boolean',
            'logout_at_provider' => 'boolean',
        ];
    }

    /** The provider written in .env, if there is one. It is never saved. */
    public static function fromEnvironment(): ?self
    {
        $config = (array) config('sso.provider', []);

        if (blank($config['issuer'] ?? null) || blank($config['client_id'] ?? null)) {
            return null;
        }

        $domains = array_values(array_filter(array_map(fn (string $domain) => Str::lower(trim($domain)), explode(',', (string) ($config['allowed_domains'] ?? '')))));
        $rules = [];

        foreach (explode(',', (string) ($config['role_map'] ?? '')) as $rule) {
            [$value, $role] = array_map(trim(...), explode('=', $rule, 2) + [1 => '']);

            if ($value !== '' && SsoRole::tryFrom($role) !== null) {
                $rules[] = ['value' => $value, 'role' => $role];
            }
        }

        $provider = new self;
        $provider->forceFill([
            'slug' => Str::slug((string) ($config['slug'] ?? '')) ?: 'sso',
            'name' => (string) (($config['name'] ?? null) ?: 'Single sign-on'),
            'issuer' => (string) $config['issuer'],
            'client_id' => (string) $config['client_id'],
            'scopes' => (string) (($config['scopes'] ?? null) ?: 'openid profile email'),
            'email_claim' => (string) (($config['email_claim'] ?? null) ?: 'email'),
            'trust_email' => (bool) ($config['trust_email'] ?? false),
            'create_users' => (bool) ($config['create_users'] ?? false),
            'allowed_domains' => $domains === [] ? null : $domains,
            'default_role' => SsoRole::tryFrom((string) ($config['default_role'] ?? ''))?->value,
            'role_claim' => ($config['role_claim'] ?? null) ?: null,
            'role_map' => $rules === [] ? null : $rules,
            'sync_roles' => (bool) ($config['sync_roles'] ?? false),
            'requires_second_factor' => (bool) ($config['requires_second_factor'] ?? false),
            'logout_at_provider' => (bool) ($config['logout_at_provider'] ?? false),
        ]);
        $provider->environmentSecret = filled($config['client_secret'] ?? null) ? (string) $config['client_secret'] : null;

        return $provider;
    }

    public function isFromEnvironment(): bool
    {
        return ! $this->exists;
    }

    public function secret(): ?string
    {
        return $this->isFromEnvironment() ? $this->environmentSecret : $this->client_secret;
    }

    /**
     * The providers people can sign in with now: the one of .env first.
     *
     * @return Collection<int, self>
     */
    public static function usable(): Collection
    {
        $providers = self::where('enabled', true)->orderBy('name')->get();
        $environment = self::fromEnvironment();

        return $environment === null
            ? $providers
            : $providers->reject(fn (self $provider) => $provider->slug === $environment->slug)->prepend($environment)->values();
    }

    public static function findUsable(string $slug): ?self
    {
        return self::usable()->first(fn (self $provider) => $provider->slug === $slug);
    }

    /**
     * What a page needs for their buttons.
     *
     * @return list<array{slug: string, name: string}>
     */
    public static function buttons(): array
    {
        return self::usable()->map(fn (self $provider) => ['slug' => $provider->slug, 'name' => $provider->name])->values()->all();
    }

    /**
     * The names of all of them by slug, also of the ones that are off.
     *
     * @return array<string, string>
     */
    public static function names(): array
    {
        $environment = self::fromEnvironment();

        return ($environment === null ? [] : [$environment->slug => $environment->name]) + self::pluck('name', 'slug')->all();
    }

    /**
     * Whether passwords and passkeys are for administrators alone. It holds
     * only while there is a provider, or taking the last one away would lock
     * everybody out.
     */
    public static function isTheOnlyWayIn(): bool
    {
        return SsoSettings::only() && self::usable()->isNotEmpty();
    }

    public function callbackUrl(): string
    {
        return route('sso.callback', ['provider' => $this->slug]);
    }

    /** @return list<string> */
    public function scopeList(): array
    {
        return array_values(array_unique(['openid', ...(preg_split('/[\s,]+/', trim($this->scopes), flags: PREG_SPLIT_NO_EMPTY) ?: [])]));
    }

    public function allowsEmail(string $email): bool
    {
        return ($this->allowed_domains ?? []) === [] || in_array(Str::lower(Str::after($email, '@')), array_map(Str::lower(...), $this->allowed_domains), true);
    }
}
