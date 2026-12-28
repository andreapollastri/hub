<?php

namespace App\Services\Backups;

use Aws\Exception\AwsException;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException;
use League\Flysystem\PhpseclibV3\UnableToEstablishAuthenticityOfHost;
use League\Flysystem\StorageAttributes;
use League\Flysystem\UnableToCreateDirectory;
use Throwable;

/**
 * The directory of the backups at a destination, whatever kind it is.
 *
 *   hub.json                                        whose backups these are
 *   README.txt                                      how to open them without Hub
 *   repositories/<project>/<repository>/<…>.zip     one zip per repository, a new one when it changes
 *   packages/<ecosystem>/<name>/<…>.zip             the same for the packages
 *   snapshots/<moment>/hub.zip, manifest.json       one directory per backup
 */
class Place
{
    private const MARKER = 'hub.json';

    /** Uploads and downloads fail for reasons that pass: this many tries, some seconds apart. */
    private const TRIES = 3;

    public function __construct(private readonly Filesystem $files, private readonly int $pause = 5, private readonly bool $directories = false) {}

    /**
     * Send a file, then read it back: what counts is what is there, not what
     * was sent.
     *
     * @return array{path: string, size: int, sha256: string}
     */
    public function put(string $path, string $file): array
    {
        $size = (int) filesize($file);
        $sha256 = (string) hash_file('sha256', $file);

        $this->insist(function () use ($path, $file, $size, $sha256) {
            $stream = fopen($file, 'rb') ?: throw new BackupException(basename($file).' cannot be read.');

            try {
                $this->files->writeStream($path, $stream);
            } finally {
                is_resource($stream) && fclose($stream);
            }

            if ($this->digest($path) !== [$size, $sha256]) {
                throw new BackupException($path.' did not arrive as it was sent.');
            }
        });

        return ['path' => $path, 'size' => $size, 'sha256' => $sha256];
    }

    /**
     * Fetch a file of a backup, and make sure it is the one that was saved.
     *
     * @param  array<string, mixed>  $file  path, size and sha256, from the manifest
     */
    public function get(array $file, string $to): void
    {
        $this->insist(function () use ($file, $to) {
            $in = $this->files->readStream($file['path']);
            $out = fopen($to, 'wb') ?: throw new BackupException($to.' cannot be written.');

            try {
                if (stream_copy_to_stream($in, $out) === false) {
                    throw new BackupException($file['path'].' could not be downloaded.');
                }
            } finally {
                fclose($out);
                is_resource($in) && fclose($in);
            }

            if (filesize($to) !== $file['size'] || hash_file('sha256', $to) !== $file['sha256']) {
                throw new BackupException($file['path'].' is not the file that was saved: it is damaged, or somebody changed it.');
            }
        });
    }

    public function write(string $path, string $text): void
    {
        $this->insist(function () use ($path, $text) {
            $this->files->write($path, $text);

            if ($this->files->read($path) !== $text) {
                throw new BackupException($path.' did not arrive as it was sent.');
            }
        });
    }

    /** The names of the backups that are whole, newest first. @return list<string> */
    public function snapshots(): array
    {
        $names = [];

        foreach ($this->sizes('snapshots') as $path => $size) {
            if (preg_match('#^snapshots/([^/]+)/manifest\.json$#', $path, $m) === 1 && Manifest::isName($m[1])) {
                $names[] = $m[1];
            }
        }

        rsort($names);

        return $names;
    }

    public function manifest(string $name, RecoveryKey $key): Manifest
    {
        if (! Manifest::isName($name)) {
            throw new BackupException('That is not the name of a backup.');
        }

        try {
            $manifest = Manifest::decode($this->files->read("snapshots/{$name}/manifest.json"), $key);
        } catch (FilesystemException $e) {
            throw new BackupException("The backup {$name} cannot be read: ".self::reason($e), previous: $e);
        }

        // A list that was copied over another one
        return $manifest->name === $name ? $manifest : throw new BackupException("The backup {$name} says it is {$manifest->name}.");
    }

    /**
     * Every file under a directory, with its size.
     *
     * @return array<string, int>
     */
    public function sizes(string $directory): array
    {
        $sizes = [];

        /** @var StorageAttributes $item */
        foreach ($this->insist(fn () => $this->files->listContents($directory, Filesystem::LIST_DEEP)->toArray()) as $item) {
            if ($item->isFile()) {
                $sizes[$item->path()] = (int) ($item['file_size'] ?? 0);
            }
        }

        return $sizes;
    }

    public function delete(string $path): void
    {
        $this->files->delete($path);
    }

    public function deleteDirectory(string $path): void
    {
        $this->files->deleteDirectory($path);
    }

    /**
     * Make sure the place works and that it is ours: two Hubs that share a
     * directory would delete each other's backups.
     */
    public function claim(string $hubId, string $url): void
    {
        $this->prepare();
        $owner = $this->files->fileExists(self::MARKER) ? json_decode($this->files->read(self::MARKER), true) : null;

        if (is_array($owner) && ($owner['id'] ?? null) !== $hubId) {
            throw new BackupException('The backups of another Hub are there already ('.($owner['url'] ?? 'unknown').'). Choose another path. To bring that Hub back on this server, run  hub-admin restore offsite  on it.');
        }

        $this->files->write(self::MARKER, json_encode(['id' => $hubId, 'url' => $url], JSON_UNESCAPED_SLASHES)."\n");
    }

    /** Write a file, read it back and delete it. */
    public function check(): void
    {
        $this->prepare();
        $path = 'check-'.bin2hex(random_bytes(6)).'.txt';
        $this->files->write($path, $path);

        if ($this->files->read($path) !== $path) {
            throw new BackupException('A file that was written there comes back different.');
        }

        $this->files->delete($path);
    }

    /** S3 has no directories. An SFTP server does, and the first one is not there yet. */
    private function prepare(): void
    {
        try {
            $this->directories && $this->files->createDirectory('');
        } catch (UnableToCreateDirectory $e) {
            throw new BackupException('The directory cannot be made there: this account may not write in that path.', previous: $e);
        }
    }

    /** What went wrong, without the pages of XML and the addresses a library puts around it. */
    public static function reason(Throwable $e): string
    {
        while ($e->getPrevious() !== null && ! $e instanceof BackupException && ! ($e instanceof AwsException && $e->getAwsErrorMessage())) {
            $e = $e->getPrevious();
        }

        $text = match (true) {
            $e instanceof AwsException && (string) $e->getAwsErrorMessage() !== '' => $e->getAwsErrorCode().': '.$e->getAwsErrorMessage(),
            $e instanceof UnableToEstablishAuthenticityOfHost => 'The server shows another key than the one it had when it was added. If it was installed again, save the destination again to accept the new one. If it was not, something is answering in its place.',
            default => $e->getMessage(),
        };
        $text = trim((string) preg_replace(['/\(see https:\S+\).*$/', '/\s+/'], ['', ' '], strip_tags($text)));

        return mb_strimwidth($text === '' ? class_basename($e) : $text, 0, 300, '…');
    }

    /** @return array{int, string} */
    private function digest(string $path): array
    {
        $stream = $this->files->readStream($path);
        $hash = hash_init('sha256');
        $size = 0;

        while (! feof($stream)) {
            $piece = fread($stream, 1024 * 1024);

            if ($piece === false) {
                break;
            }

            $size += strlen($piece);
            hash_update($hash, $piece);
        }

        is_resource($stream) && fclose($stream);

        return [$size, hash_final($hash)];
    }

    private function insist(callable $what): mixed
    {
        for ($try = 1; ; $try++) {
            try {
                return $what();
            } catch (FilesystemException|BackupException $e) {
                if ($try === self::TRIES) {
                    throw $e;
                }

                sleep($this->pause * $try);
            }
        }
    }
}
