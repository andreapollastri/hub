<?php

namespace App\Services\Backups;

use App\Models\Setting;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use phpseclib3\Crypt\EC;

/**
 * What all the destinations share: the recovery key, how long backups are
 * kept, and the SSH key Hub shows to SFTP servers.
 */
class BackupSettings
{
    private const KEY = 'backups';

    public function recoveryKey(): RecoveryKey
    {
        return RecoveryKey::parse($this->secret('recovery_key', fn () => RecoveryKey::generate()->text));
    }

    /** The checksum of the recovery sheet an administrator downloaded last. */
    public function savedSheet(): ?string
    {
        return $this->read()['sheet'] ?? null;
    }

    public function rememberSheet(string $checksum): void
    {
        Setting::write(self::KEY, ['sheet' => $checksum] + $this->read());
    }

    /** Tells the backups of this Hub from the ones of another that uses the same bucket. */
    public function hubId(): string
    {
        return $this->once('hub_id', fn () => strtolower((string) Str::ulid()));
    }

    /** The private half of the SSH key for SFTP. */
    public function sshKey(): string
    {
        return $this->secret('ssh_key', fn () => EC::createKey('Ed25519')->toString('OpenSSH'));
    }

    /** The public half: the line for the authorized_keys file of the other server. */
    public function sshPublicKey(): string
    {
        return EC::loadPrivateKey($this->sshKey())->getPublicKey()->toString('OpenSSH', ['comment' => 'hub-backups@'.(parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'hub')]);
    }

    public function retention(): Retention
    {
        $keep = $this->read()['keep'] ?? [];
        $default = new Retention;

        return new Retention($keep['daily'] ?? $default->daily, $keep['weekly'] ?? $default->weekly, $keep['monthly'] ?? $default->monthly);
    }

    /** Whether the mirrored packages are saved too, and not only the private ones. */
    public function mirrors(): bool
    {
        return (bool) ($this->read()['mirrors'] ?? false);
    }

    public function change(Retention $keep, bool $mirrors): void
    {
        Setting::write(self::KEY, ['keep' => ['daily' => $keep->daily, 'weekly' => $keep->weekly, 'monthly' => $keep->monthly], 'mirrors' => $mirrors] + $this->read());
    }

    /** @return array<string, mixed> */
    private function read(): array
    {
        return Setting::read(self::KEY);
    }

    private function secret(string $name, callable $make): string
    {
        try {
            return Crypt::decryptString($this->once($name, fn () => Crypt::encryptString($make())));
        } catch (DecryptException) {
            throw new BackupException('The APP_KEY of this Hub is not the one its backups were set up with. Put the old APP_KEY back in .env.');
        }
    }

    /** A value that is made the first time it is needed, and never changes. */
    private function once(string $name, callable $make): string
    {
        $settings = $this->read();

        if (! isset($settings[$name])) {
            $settings[$name] = $make();
            Setting::write(self::KEY, $settings);
        }

        return $settings[$name];
    }
}
