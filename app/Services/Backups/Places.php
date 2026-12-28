<?php

namespace App\Services\Backups;

use App\Models\BackupDestination;
use Aws\S3\S3Client;
use Illuminate\Contracts\Encryption\DecryptException;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter;
use League\Flysystem\Filesystem;
use League\Flysystem\PhpseclibV3\SftpAdapter;
use League\Flysystem\PhpseclibV3\SftpConnectionProvider;
use League\Flysystem\UnixVisibility\PortableVisibilityConverter;
use League\Flysystem\Visibility;
use phpseclib3\Net\SSH2;

/**
 * Opens the place a destination is about.
 */
class Places
{
    public function __construct(private readonly BackupSettings $settings) {}

    /** @param  bool  $patient  false for a page somebody waits for */
    public function open(BackupDestination $destination, bool $patient = true): Place
    {
        try {
            $config = $destination->config;
        } catch (DecryptException) {
            throw new BackupException('The APP_KEY of this Hub changed, so how to sign in at '.$destination->name.' cannot be read any more. Put the old APP_KEY back in .env, or add the destination again.');
        }

        return new Place($this->filesystem($destination->driver, $config, $patient), $patient ? 5 : 0, $destination->driver === BackupDestination::SFTP);
    }

    /** @param  array<string, mixed>  $config */
    protected function filesystem(string $driver, array $config, bool $patient): Filesystem
    {
        $adapter = $driver === BackupDestination::S3 ? $this->s3($config, $patient) : $this->sftp($config, $patient);

        // Whatever is written there is for this account alone
        return new Filesystem($adapter, ['visibility' => Visibility::PRIVATE, 'directory_visibility' => Visibility::PRIVATE]);
    }

    /** @param  array<string, mixed>  $config */
    private function s3(array $config, bool $patient): AwsS3V3Adapter
    {
        $endpoint = (string) ($config['endpoint'] ?? '');

        $client = new S3Client([
            'version' => 'latest',
            'region' => $config['region'],
            'credentials' => ['key' => $config['key'], 'secret' => $config['secret']],
            'use_path_style_endpoint' => $endpoint !== '',
            // Newer than what most S3-compatible services understand. Hub checks what it sends by itself.
            'request_checksum_calculation' => 'when_required',
            'response_checksum_validation' => 'when_required',
            'retries' => $patient ? 3 : 0,
            'http' => ['connect_timeout' => 10] + ($patient ? [] : ['timeout' => 20]),
        ] + ($endpoint === '' ? [] : ['endpoint' => $endpoint]));

        return new AwsS3V3Adapter($client, $config['bucket'], (string) ($config['path'] ?? ''));
    }

    /** @param  array<string, mixed>  $config */
    private function sftp(array $config, bool $patient): SftpAdapter
    {
        return new SftpAdapter(new SftpConnectionProvider(
            host: $config['host'],
            username: $config['username'],
            password: $config['auth'] === 'password' ? $config['password'] : null,
            // The sheet of a Hub that is gone brings its key along
            privateKey: $config['auth'] === 'key' ? ($config['private_key'] ?? $this->settings->sshKey()) : null,
            port: (int) $config['port'],
            timeout: $patient ? 60 : 15,
            maxTries: $patient ? 3 : 0,
            hostFingerprint: $config['host_key'],
        ), $config['path'], PortableVisibilityConverter::fromArray(['file' => ['private' => 0600], 'dir' => ['private' => 0700]]));
    }

    /**
     * The fingerprint of an SFTP server, as ssh writes it. It is read once,
     * when the destination is added; afterwards a server that shows another
     * key is not the same server, and gets neither the password nor a file.
     */
    public function hostKey(string $host, int $port): string
    {
        $key = rescue(fn () => (new SSH2($host, $port, 15))->getServerPublicHostKey(), report: false);

        if (! is_string($key) || ! str_contains($key, ' ')) {
            throw new BackupException("No SSH server answers at {$host}, port {$port}.");
        }

        return 'SHA256:'.rtrim(base64_encode(hash('sha256', (string) base64_decode(explode(' ', $key)[1]), true)), '=');
    }
}
