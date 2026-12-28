<?php

namespace App\Services\Ssh;

use App\Models\Repository;

/**
 * How Git reaches this Hub over SSH: whether it does, and the addresses.
 * The server side is in installer/ssh and in the "ssh" of hub-admin.
 */
final class SshAccess
{
    public static function enabled(): bool
    {
        return (bool) config('hub.ssh.enabled');
    }

    /** "git@hub.example.com", for the commands a person types. */
    public static function login(): string
    {
        return config('hub.ssh.user').'@'.self::host();
    }

    public static function host(): string
    {
        return (string) (config('hub.ssh.host') ?: parse_url((string) config('app.url'), PHP_URL_HOST));
    }

    public static function port(): int
    {
        return (int) config('hub.ssh.port');
    }

    /** The short form everybody knows, or the long one when the port is another. */
    public static function cloneUrl(Repository $repository): ?string
    {
        if (! self::enabled()) {
            return null;
        }

        return self::port() === 22
            ? self::login().':'.$repository->fullName().'.git'
            : 'ssh://'.self::login().':'.self::port().'/'.$repository->fullName().'.git';
    }

    /**
     * The fingerprints of the server itself, for the question SSH asks the
     * first time: "The authenticity of host … can't be established".
     *
     * @return list<array{type: string, fingerprint: string}>
     */
    public static function hostFingerprints(): array
    {
        $keys = [];

        foreach (glob((string) config('hub.ssh.host_keys')) ?: [] as $file) {
            $parts = explode(' ', trim((string) @file_get_contents($file)));

            if (count($parts) >= 2) {
                $keys[] = ['type' => strtoupper(str_replace(['ssh-', 'ecdsa-sha2-nistp256'], ['', 'ecdsa'], $parts[0])), 'fingerprint' => PublicKey::fingerprintOf($parts[1])];
            }
        }

        return $keys;
    }
}
