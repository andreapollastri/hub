<?php

namespace App\Services\Backups;

use Illuminate\Support\Carbon;

/**
 * What one backup is made of: the zip of Hub, and the zip of every repository
 * and package as it was that day. Most of them were uploaded by an earlier
 * backup and have not changed since. It is not encrypted, so that a list of
 * backups can be read without the key, and it is signed with the key, so
 * that nobody else can write one.
 *
 * @phpstan-type File array{path: string, size: int, sha256: string}
 */
final class Manifest
{
    public const FORMAT = 1;

    private const JSON = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    /**
     * @param  array{id: string, url: string, version: string|null}  $hub
     * @param  array<string, mixed>  $archive  the zip of Hub: path, size, sha256
     * @param  list<array<string, mixed>>  $repositories
     * @param  list<array<string, mixed>>  $packages
     * @param  list<string>  $problems
     */
    public function __construct(
        public readonly string $name,
        public readonly array $hub,
        public readonly string $keyId,
        public readonly bool $mirrors,
        public readonly array $archive,
        public readonly array $repositories,
        public readonly array $packages,
        public readonly array $problems = [],
    ) {}

    /** The name of a backup is its moment, in UTC. */
    public static function nameFor(Carbon $moment): string
    {
        return $moment->copy()->utc()->format('Ymd-His');
    }

    public static function isName(string $name): bool
    {
        return preg_match('/^\d{8}-\d{6}$/', $name) === 1;
    }

    public static function moment(string $name): Carbon
    {
        return Carbon::createFromFormat('Ymd-His', $name, 'UTC');
    }

    public function encode(RecoveryKey $key): string
    {
        $data = [
            'format' => self::FORMAT,
            'name' => $this->name,
            'created_at' => self::moment($this->name)->toIso8601ZuluString(),
            'hub' => $this->hub,
            'key_id' => $this->keyId,
            'mirrors' => $this->mirrors,
            'archive' => $this->archive,
            'repositories' => $this->repositories,
            'packages' => $this->packages,
            'problems' => $this->problems,
        ];

        return json_encode($data + ['signature' => $key->sign(json_encode($data, self::JSON))], self::JSON)."\n";
    }

    public static function decode(string $json, RecoveryKey $key): self
    {
        $data = json_decode($json, true);

        if (! is_array($data) || ! is_string($data['signature'] ?? null)) {
            throw new BackupException('The list of what is in this backup is damaged.');
        }

        if (($data['format'] ?? 0) > self::FORMAT) {
            throw new BackupException('This backup was made by a newer Hub: update this one first.');
        }

        if (($data['key_id'] ?? null) !== $key->id()) {
            throw new BackupException('This backup was locked with another recovery key.');
        }

        $signature = $data['signature'];
        unset($data['signature']);

        if (! hash_equals($key->sign(json_encode($data, self::JSON)), $signature)) {
            throw new BackupException('The list of what is in this backup was changed by somebody without the recovery key.');
        }

        return new self($data['name'], $data['hub'], $data['key_id'], $data['mirrors'], $data['archive'], $data['repositories'], $data['packages'], $data['problems']);
    }

    /** @return list<array<string, mixed>> every zip this backup needs */
    public function files(): array
    {
        return [$this->archive, ...$this->repositories, ...$this->packages];
    }

    public function size(): int
    {
        return array_sum(array_column($this->files(), 'size'));
    }

    /** @return array<string, mixed>|null */
    public function repository(string $key): ?array
    {
        return collect($this->repositories)->firstWhere('key', $key);
    }
}
