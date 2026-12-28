<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;

/**
 * A place backups are sent to: a bucket or a directory of an SFTP server.
 * How to sign in there is encrypted and never sent back to a browser.
 */
class BackupDestination extends Model
{
    public const S3 = 's3';

    public const SFTP = 'sftp';

    /** What the pages never show. */
    public const HIDDEN = ['secret', 'password'];

    /** Days without a backup. */
    private const LATE = 3;

    protected $fillable = ['name', 'driver', 'config', 'enabled'];

    protected $hidden = ['config'];

    protected function casts(): array
    {
        return [
            'config' => 'encrypted:array',
            'enabled' => 'boolean',
            'last_ok_at' => 'datetime',
            'failing_since' => 'datetime',
            'tested_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<BackupRun, $this>
     */
    public function runs(): HasMany
    {
        return $this->hasMany(BackupRun::class);
    }

    /** Every night there should be one: when days go by without, something else than the destination is wrong. */
    public function isLate(): bool
    {
        return $this->enabled && ($this->last_ok_at ?? $this->created_at)?->lt(now()->subDays(self::LATE)) === true;
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeInTrouble(Builder $query): void
    {
        $query->where('enabled', true)->where(fn (Builder $query) => $query
            ->whereNotNull('failing_since')
            ->orWhereRaw('coalesce(last_ok_at, created_at) < ?', [now()->subDays(self::LATE)->toDateTimeString()]));
    }

    /** Where it is, in one line. */
    public function place(): string
    {
        $config = $this->config;
        $path = trim((string) ($config['path'] ?? ''), '/');

        return $this->driver === self::S3
            ? $config['bucket'].($path === '' ? '' : '/'.$path).(empty($config['endpoint']) ? '' : ' at '.parse_url((string) $config['endpoint'], PHP_URL_HOST))
            : $config['username'].'@'.$config['host'].($config['port'] === 22 ? '' : ':'.$config['port']).':'.$config['path'];
    }

    /** @return array<string, mixed> for the form that changes it */
    public function visibleConfig(): array
    {
        return Arr::except($this->config, self::HIDDEN);
    }
}
