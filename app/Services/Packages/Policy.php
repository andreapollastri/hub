<?php

namespace App\Services\Packages;

use App\Enums\Ecosystem;
use App\Models\Package;
use App\Models\Setting;

/**
 * The rules of the registry. One set for the whole server, edited by an
 * administrator under Packages, Rules.
 */
final class Policy
{
    public const KEY = 'packages.policy';

    public const LONGEST_COOLDOWN = 90;

    public const PATTERN = '{^@?[A-Za-z0-9*][A-Za-z0-9._~*-]*(/[A-Za-z0-9*][A-Za-z0-9._~*-]*)?$}D';

    /**
     * @param  list<string>  $trusted  Names that skip the waiting time and the install script rule
     * @param  list<string>  $denied  Names that are never served
     * @param  list<string>  $allowed  When not empty, the only public names that are mirrored
     * @param  list<string>  $reserved  Names that are private: never asked to the public registry
     * @param  list<string>  $direct  Public names that go around the mirror: no copy, no rules
     */
    public function __construct(
        public bool $composerMirror = true,
        public bool $npmMirror = true,
        // "allow": a public package is mirrored the first time it is asked for. "review": an administrator approves it first.
        public string $newPackages = 'allow',
        // Days a release waits before it is served. Most poisoned releases are found and removed within days.
        // A mirrored package can have a number of its own: see cooldownOf().
        public int $cooldownDays = 3,
        // Versions with a known advisory of this severity or worse are refused.
        public string $advisories = 'high',
        // Versions whose archive has a finding of this severity or worse are refused.
        public string $scan = 'high',
        public bool $devVersions = true,
        // "allow" or "block": npm packages that run a script when they are installed.
        public string $installScripts = 'allow',
        public array $trusted = [],
        public array $denied = [],
        public array $allowed = [],
        public array $reserved = [],
        public array $direct = [],
        public int $revision = 1,
    ) {}

    public static function current(): self
    {
        return self::fromArray(Setting::read(self::KEY));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $default = new self;
        $list = fn (string $key): array => array_values(array_filter(array_map('strval', (array) ($data[$key] ?? [])), fn (string $p) => preg_match(self::PATTERN, $p) === 1));
        $choice = fn (string $key, array $among, string $fallback): string => in_array($data[$key] ?? null, $among, true) ? $data[$key] : $fallback;

        return new self(
            composerMirror: (bool) ($data['composer_mirror'] ?? $default->composerMirror),
            npmMirror: (bool) ($data['npm_mirror'] ?? $default->npmMirror),
            newPackages: $choice('new_packages', ['allow', 'review'], $default->newPackages),
            cooldownDays: max(0, min(self::LONGEST_COOLDOWN, (int) ($data['cooldown_days'] ?? $default->cooldownDays))),
            advisories: $choice('advisories', [Severity::OFF, ...Severity::LEVELS], $default->advisories),
            scan: $choice('scan', [Severity::OFF, 'medium', 'high', 'critical'], $default->scan),
            devVersions: (bool) ($data['dev_versions'] ?? $default->devVersions),
            installScripts: $choice('install_scripts', ['allow', 'block'], $default->installScripts),
            trusted: $list('trusted'),
            denied: $list('denied'),
            allowed: $list('allowed'),
            reserved: $list('reserved'),
            direct: $list('direct'),
            revision: max(1, (int) ($data['revision'] ?? 1)),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'composer_mirror' => $this->composerMirror,
            'npm_mirror' => $this->npmMirror,
            'new_packages' => $this->newPackages,
            'cooldown_days' => $this->cooldownDays,
            'advisories' => $this->advisories,
            'scan' => $this->scan,
            'dev_versions' => $this->devVersions,
            'install_scripts' => $this->installScripts,
            'trusted' => $this->trusted,
            'denied' => $this->denied,
            'allowed' => $this->allowed,
            'reserved' => $this->reserved,
            'direct' => $this->direct,
            'revision' => $this->revision,
        ];
    }

    public function save(): void
    {
        $this->revision++;

        Setting::write(self::KEY, $this->toArray());
    }

    public function mirrors(Ecosystem $ecosystem): bool
    {
        return $ecosystem === Ecosystem::Composer ? $this->composerMirror : $this->npmMirror;
    }

    public function isTrusted(string $name): bool
    {
        return self::matches($this->trusted, $name);
    }

    /**
     * Days a release of this package waits: its own number when an
     * administrator gave it one, else the one of the rules.
     */
    public function cooldownOf(Package $package): int
    {
        return $package->cooldown_days ?? $this->usualCooldown($package->name);
    }

    /**
     * Days a release waits when its package has no number of its own.
     */
    public function usualCooldown(string $name): int
    {
        return $this->isTrusted($name) ? 0 : $this->cooldownDays;
    }

    public function isDenied(string $name): bool
    {
        return self::matches($this->denied, $name);
    }

    /**
     * A private name: it is never looked up on the public registry, so a
     * stranger who publishes it there cannot slip it into a project.
     */
    public function isReserved(string $name): bool
    {
        return self::matches($this->reserved, $name);
    }

    /**
     * Whether a client is sent to the public registry for this package. A
     * private name never is, and a blocked one is not served in any way.
     */
    public function isDirect(string $name): bool
    {
        return self::matches($this->direct, $name) && ! $this->isReserved($name) && ! $this->isDenied($name);
    }

    /**
     * Whether a public package may be mirrored at all.
     */
    public function admits(Ecosystem $ecosystem, string $name): bool
    {
        if ($this->isDenied($name)) {
            return false;
        }

        $allowed = array_values(array_filter($this->allowed, fn (string $pattern) => Ecosystem::ofPattern($pattern) === $ecosystem));

        return $allowed === [] || self::matches($allowed, $name);
    }

    /**
     * @param  list<string>  $patterns  Exact names, or names with "*" for any run of characters
     */
    public static function matches(array $patterns, string $name): bool
    {
        foreach ($patterns as $pattern) {
            if ($pattern === $name || preg_match('{^'.str_replace('\*', '.*', preg_quote($pattern, '{}')).'$}D', $name) === 1) {
                return true;
            }
        }

        return false;
    }
}
