<?php

namespace App\Services\Backups;

use ZipArchive;

/**
 * Writes and opens the zips of a backup. They are ordinary zips with AES-256
 * encryption: 7-Zip and the like open them with the recovery key, on a day
 * when there is no Hub.
 */
final class Sealer
{
    public function __construct(private readonly RecoveryKey $key) {}

    /**
     * @param  array<string, string>  $texts  what to write, by name
     * @param  array<string, string>  $files  paths of files, by name
     */
    public function seal(string $zip, array $texts, array $files = []): void
    {
        @unlink($zip);
        $archive = new ZipArchive;

        if ($archive->open($zip, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new BackupException('A backup cannot be written in '.dirname($zip).'.');
        }

        $archive->setPassword($this->key->text);

        foreach ($texts as $name => $text) {
            $archive->addFromString($name, $text);
            $archive->setEncryptionName($name, ZipArchive::EM_AES_256);
        }

        foreach ($files as $name => $path) {
            $archive->addFile($path, $name);
            $archive->setEncryptionName($name, ZipArchive::EM_AES_256);

            // Git and the package managers have compressed theirs already
            if (! str_ends_with($name, '.sqlite')) {
                $archive->setCompressionName($name, ZipArchive::CM_STORE);
            }
        }

        // The work is done here, so this is where a full disk shows up
        if (! @$archive->close()) {
            @unlink($zip);
            throw new BackupException('A backup could not be written: '.($archive->getStatusString() ?: 'is the disk full?'));
        }

        chmod($zip, 0600);
    }

    /**
     * Unpack a zip into a directory.
     *
     * @return list<string> the names of what was in it
     */
    public function open(string $zip, string $directory): array
    {
        $archive = new ZipArchive;

        if ($archive->open($zip, ZipArchive::RDONLY) !== true) {
            throw new BackupException(basename($zip).' is damaged: it does not open.');
        }

        $archive->setPassword($this->key->text);
        $names = [];

        for ($n = 0; $n < $archive->numFiles; $n++) {
            $name = (string) $archive->getNameIndex($n);

            // Hub wrote it, but it comes from somewhere else
            if ($name === '' || str_starts_with($name, '/') || str_contains($name, '\\') || str_contains($name, "\0") || in_array('..', explode('/', $name), true)) {
                throw new BackupException(basename($zip).' holds a file with a name Hub never writes.');
            }

            $names[] = $name;
        }

        if (! is_dir($directory)) {
            mkdir($directory, 0700, true);
        }

        $done = @$archive->extractTo($directory);
        $why = $archive->getStatusString();
        $archive->close();

        if (! $done) {
            throw new BackupException(basename($zip).' did not open with this recovery key'.($why ? ' ('.$why.')' : '').'.');
        }

        return $names;
    }
}
