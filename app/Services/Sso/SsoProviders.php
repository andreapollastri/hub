<?php

namespace App\Services\Sso;

use App\Enums\AuditAction;
use App\Enums\SsoRole;
use App\Models\SsoIdentity;
use App\Models\SsoProvider;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The providers of single sign-on, for the administrators. There is no API
 * for this: whoever adds a provider can come in as anybody.
 */
final class SsoProviders
{
    private const SWITCHES = ['enabled', 'trust_email', 'create_users', 'sync_roles', 'requires_second_factor', 'logout_at_provider'];

    public function __construct(private readonly AuditLog $audit) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function save(?SsoProvider $provider, array $input, User $by): SsoProvider
    {
        $data = $this->validate($input);
        $new = $provider === null;
        $provider ??= new SsoProvider(['slug' => $this->freeSlug($data['name'])]);
        $moved = ! $new && rtrim($provider->issuer, '/') !== rtrim($data['issuer'], '/');

        if (blank($data['client_secret'])) {
            // The secret of one provider must not be sent to another because somebody changed the address and forgot it
            if ($moved && $provider->secret() !== null) {
                throw ValidationException::withMessages(['client_secret' => 'The address is another one: write the secret of that provider too.']);
            }

            unset($data['client_secret']);
        }

        if ($moved) {
            OidcClient::for($provider)->forget();
        }

        $provider->fill($data);
        $changed = array_keys($provider->getDirty());
        $provider->save();

        if ($new || $changed !== []) {
            $this->audit->record(AuditAction::SsoChanged, $by, subject: $provider->name.($new ? ' added' : ' changed'), details: [
                'address' => $provider->issuer,
                ...($new ? [] : ['changed' => str_replace('_', ' ', implode(', ', $changed))]),
            ]);
        }

        $this->keepADoorOpen($by);

        return $provider;
    }

    /** People keep their accounts. What tied them to the provider goes. */
    public function remove(SsoProvider $provider, User $by): void
    {
        OidcClient::for($provider)->forget();
        SsoIdentity::where('provider', $provider->slug)->delete();
        $provider->delete();
        $this->audit->record(AuditAction::SsoChanged, $by, subject: $provider->name.' removed');
        $this->keepADoorOpen($by);
    }

    /**
     * Read the configuration and the keys of a provider, without signing anybody in.
     *
     * @return array{slug: string, works: bool, message: string}
     */
    public function test(SsoProvider $provider): array
    {
        $client = OidcClient::for($provider);
        $client->forget();

        try {
            $host = parse_url($client->discovery()->authorizationEndpoint, PHP_URL_HOST);
            $client->keys();

            return ['slug' => $provider->slug, 'works' => true, 'message' => $provider->name.' answers. People sign in at '.$host.'.'];
        } catch (SsoException $e) {
            return ['slug' => $provider->slug, 'works' => false, 'message' => $e->getMessage()];
        }
    }

    public function setOnly(bool $only, User $by): void
    {
        if ($only && SsoProvider::usable()->isEmpty()) {
            throw ValidationException::withMessages(['only' => 'Add a provider and turn it on first.']);
        }

        if ($only !== SsoSettings::only()) {
            SsoSettings::setOnly($only);
            $this->audit->record(AuditAction::SsoChanged, $by, subject: 'Single sign-on only: '.($only ? 'on' : 'off'));
        }
    }

    /** Untie an account from the person of a provider: the next one with its address can take it. */
    public function untie(SsoIdentity $identity, User $by): void
    {
        $identity->delete();
        $this->audit->record(AuditAction::SsoUnlinked, $by, subject: SsoProvider::names()[$identity->provider] ?? $identity->provider, person: $identity->user);
    }

    /**
     * What ties an account to the providers, for the pages.
     *
     * @return list<array{id: int, slug: string, name: string, email: string|null, last_login_at: int|null}>
     */
    public static function of(User $user): array
    {
        $names = SsoProvider::names();

        return $user->ssoIdentities()->orderBy('provider')->get()->map(fn (SsoIdentity $identity) => [
            'id' => $identity->id,
            'slug' => $identity->provider,
            'name' => $names[$identity->provider] ?? $identity->provider,
            'email' => $identity->email,
            'last_login_at' => $identity->last_login_at?->timestamp,
        ])->all();
    }

    /** @return list<array<string, mixed>> */
    public static function present(): array
    {
        $people = SsoIdentity::toBase()->selectRaw('provider, count(distinct user_id) as people')->groupBy('provider')->pluck('people', 'provider');
        $environment = SsoProvider::fromEnvironment();

        return SsoProvider::orderBy('name')->get()->reject(fn (SsoProvider $provider) => $provider->slug === $environment?->slug)
            ->when($environment !== null, fn ($providers) => $providers->prepend($environment))
            ->map(fn (SsoProvider $provider) => [
                'id' => $provider->id,
                ...$provider->only('slug', 'name', 'preset', 'issuer', 'client_id', 'scopes', 'email_claim', 'default_role', 'role_claim', ...self::SWITCHES),
                'has_secret' => filled($provider->secret()),
                'allowed_domains' => implode(', ', $provider->allowed_domains ?? []),
                'role_map' => $provider->role_map ?? [],
                'callback_url' => $provider->callbackUrl(),
                'launch_url' => route('sso.redirect', $provider->slug),
                'from_environment' => $provider->isFromEnvironment(),
                'people' => (int) ($people[$provider->slug] ?? 0),
            ])->values()->all();
    }

    /** Nobody but the administrators could come in without a provider: passwords are back when the last one goes. */
    private function keepADoorOpen(User $by): void
    {
        if (SsoSettings::only() && SsoProvider::usable()->isEmpty()) {
            $this->setOnly(false, $by);
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function validate(array $input): array
    {
        $data = Validator::make($input, [
            'name' => ['required', 'string', 'max:120'],
            'preset' => ['required', Rule::in(SsoPresets::ids())],
            'issuer' => ['required', 'string', 'max:255', 'url:http,https', 'not_regex:/[{}?#]/'],
            'client_id' => ['required', 'string', 'max:255'],
            'client_secret' => ['nullable', 'string', 'max:2000'],
            'scopes' => ['required', 'string', 'max:255', 'regex:/^[\w:.\/\- ]+$/'],
            'email_claim' => ['required', 'string', 'max:64', 'regex:/^[\w:.\/\-]+$/'],
            'allowed_domains' => ['nullable', 'string', 'max:1000'],
            'default_role' => ['nullable', Rule::enum(SsoRole::class)],
            'role_claim' => ['nullable', 'string', 'max:120', 'regex:/^[\w:.\/\-]+$/'],
            'role_map' => ['nullable', 'array', 'max:50'],
            'role_map.*.value' => ['required', 'string', 'max:255'],
            'role_map.*.role' => ['required', Rule::enum(SsoRole::class)],
            ...array_fill_keys(self::SWITCHES, ['boolean']),
        ], [
            'issuer.not_regex' => 'Put what your provider says in the place of the parts in curly brackets.',
        ])->validate();

        $domains = array_values(array_unique(array_filter(array_map(
            fn (string $domain) => Str::lower(ltrim(trim($domain), '@')),
            preg_split('/[\s,;]+/', (string) ($data['allowed_domains'] ?? '')) ?: [],
        ))));

        foreach ($domains as $domain) {
            if (filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false || ! str_contains($domain, '.')) {
                throw ValidationException::withMessages(['allowed_domains' => $domain.' is not a domain.']);
            }
        }

        return [
            ...$data,
            'issuer' => trim($data['issuer']),
            'client_secret' => $data['client_secret'] ?? null,
            'default_role' => $data['default_role'] ?? null,
            'role_claim' => $data['role_claim'] ?? null,
            'allowed_domains' => $domains === [] ? null : $domains,
            'role_map' => blank($data['role_map'] ?? null) ? null : array_map(fn (array $rule) => ['value' => $rule['value'], 'role' => $rule['role']], array_values($data['role_map'])),
            ...array_map(fn (string $switch) => (bool) ($data[$switch] ?? false), array_combine(self::SWITCHES, self::SWITCHES)),
        ];
    }

    private function freeSlug(string $name): string
    {
        $base = Str::limit(Str::slug($name) ?: 'provider', 48, '');
        $slug = $base;

        for ($n = 2; SsoProvider::where('slug', $slug)->exists() || SsoProvider::fromEnvironment()?->slug === $slug; $n++) {
            $slug = $base.'-'.$n;
        }

        return $slug;
    }
}
