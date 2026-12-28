<?php

namespace App\Services\Backups;

use App\Models\BackupDestination;

/**
 * Everything a restore needs on a day when this server is gone, in one file:
 * the recovery key, and how to reach every destination.
 */
class RecoverySheet
{
    public function __construct(private readonly BackupSettings $settings) {}

    /** "never" downloaded, "old" when a destination was added or changed since, or "saved". */
    public function state(): string
    {
        $saved = $this->settings->savedSheet();

        return match (true) {
            $saved === null => 'never',
            $saved !== hash('sha256', $this->write()) => 'old',
            default => 'saved',
        };
    }

    public function markSaved(): void
    {
        $this->settings->rememberSheet(hash('sha256', $this->write()));
    }

    public function write(): string
    {
        return json_encode([
            'about' => 'The recovery sheet of '.url('/').'. Keep it like a password, and not on that server. On a new one, install Hub and run: sudo hub-admin restore offsite THIS-FILE',
            'recovery_key' => $this->settings->recoveryKey()->text,
            'destinations' => BackupDestination::orderBy('id')->get()->map(fn (BackupDestination $destination) => [
                'name' => $destination->name,
                'driver' => $destination->driver,
            ] + $destination->config + ($destination->driver === BackupDestination::SFTP && $destination->config['auth'] === 'key' ? ['private_key' => $this->settings->sshKey()] : [])),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
    }

    /**
     * Read a sheet, also one that was written by hand with the fields that matter.
     *
     * @return array{RecoveryKey, list<BackupDestination>}
     */
    public static function read(string $json): array
    {
        $data = json_decode($json, true);

        if (! is_array($data) || ! is_string($data['recovery_key'] ?? null) || ! is_array($data['destinations'] ?? null) || $data['destinations'] === []) {
            throw new BackupException('That is not a recovery sheet: it needs a "recovery_key" and "destinations".');
        }

        $destinations = [];

        foreach (array_values($data['destinations']) as $row) {
            $needed = match ($row['driver'] ?? null) {
                BackupDestination::S3 => ['bucket', 'key', 'secret'],
                BackupDestination::SFTP => ['host', 'username', 'path'],
                default => throw new BackupException('The "driver" of a destination is s3 or sftp.'),
            };

            if (($missing = array_diff($needed, array_keys(array_filter($row)))) !== []) {
                throw new BackupException('A destination of the recovery sheet lacks: '.implode(', ', $missing).'.');
            }

            $config = $row + ($row['driver'] === BackupDestination::S3
                ? ['region' => 'us-east-1', 'endpoint' => null, 'path' => '']
                : ['port' => 22, 'auth' => isset($row['private_key']) ? 'key' : 'password', 'password' => null, 'host_key' => null]);

            $destinations[] = new BackupDestination(['name' => $row['name'] ?? $row['driver'], 'driver' => $row['driver'], 'config' => collect($config)->except(['name', 'driver'])->all()]);
        }

        return [RecoveryKey::parse($data['recovery_key']), $destinations];
    }
}
