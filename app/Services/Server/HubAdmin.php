<?php

namespace App\Services\Server;

use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * What the web pages may ask of root: a handful of hub-admin commands, written
 * word for word in /etc/sudoers.d/hub-web by hub-admin itself. sudo refuses
 * any other, so nothing that comes from a browser reaches a shell as root.
 */
class HubAdmin
{
    /** Hub was installed on this server by its installer, and not by hand or for development. */
    public function present(): bool
    {
        return is_file((string) config('hub.server.admin'));
    }

    /**
     * @param  list<string>  $arguments
     */
    public function run(array $arguments): void
    {
        $result = Process::timeout(150)->run(['sudo', '-n', (string) config('hub.server.admin'), ...$arguments]);

        if ($result->failed()) {
            // hub-admin writes for a terminal: "ERROR: another update is running", in red
            $said = trim((string) preg_replace('/\e\[[0-9;]*m/', '', $result->errorOutput() ?: $result->output()));
            $said = trim((string) preg_replace('/^ERROR:\s*/m', '', $said));

            throw new RuntimeException(match (true) {
                $said === '' => 'The server did not carry it out: see /var/log/hub-admin.log.',
                str_contains($said, 'password is required'), str_contains($said, 'sudo:') => 'The server does not let the web pages do this yet: run  hub-admin update --force  on it once.',
                default => ucfirst($said),
            });
        }
    }

    /**
     * What hub-admin wrote down for the pages, or nothing.
     *
     * @return array<string, mixed>
     */
    public static function state(string $path): array
    {
        $state = is_file($path) && is_readable($path) ? json_decode((string) file_get_contents($path), true) : null;

        return is_array($state) ? $state : [];
    }

    /**
     * Whether the work a state file calls "running" is really going: a server
     * that was switched off in the middle leaves the word behind.
     *
     * @param  array<string, mixed>  $state
     */
    public static function alive(array $state): bool
    {
        if (($state['status'] ?? null) !== 'running') {
            return false;
        }

        $pid = $state['pid'] ?? null;

        return is_int($pid) ? self::processExists($pid) : self::time($state['started_at'] ?? null) > time() - 120;
    }

    public static function processExists(?int $pid): bool
    {
        // Without /proc (a computer that is not Linux) nobody can tell: believe it
        return $pid !== null && (! is_dir('/proc/self') || is_dir('/proc/'.$pid));
    }

    public static function time(mixed $date): ?int
    {
        return is_string($date) && $date !== '' ? (strtotime($date) ?: null) : null;
    }
}
