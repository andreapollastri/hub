<?php

namespace App\Services\Packages\Scan;

use Generator;
use RuntimeException;
use ZipArchive;

/**
 * Reads the entries of a zip or a gzipped tar without ever writing one of
 * them to disk: nothing an archive names can land outside it, and a file is
 * read only as far as the caller asks.
 */
final class ArchiveReader
{
    private ?ZipArchive $zip = null;

    private int $index = 0;

    /** @var resource|null */
    private $tar = null;

    private int $left = 0;

    private int $padding = 0;

    private function __construct() {}

    public static function open(string $path): self
    {
        $reader = new self;
        $magic = (string) @file_get_contents($path, false, null, 0, 4);

        if (str_starts_with($magic, "PK\x03\x04") || str_starts_with($magic, "PK\x05\x06")) {
            $reader->zip = new ZipArchive;

            if ($reader->zip->open($path, ZipArchive::RDONLY) !== true) {
                throw new RuntimeException('The zip archive cannot be opened.');
            }

            return $reader;
        }

        if (str_starts_with($magic, "\x1f\x8b")) {
            $reader->tar = gzopen($path, 'rb') ?: throw new RuntimeException('The archive cannot be opened.');

            return $reader;
        }

        throw new RuntimeException('Neither a zip nor a gzipped tar archive.');
    }

    /**
     * @return Generator<int, ArchiveEntry>
     */
    public function entries(): Generator
    {
        return $this->zip !== null ? $this->zipEntries() : $this->tarEntries();
    }

    /**
     * The first bytes of the entry that was just returned.
     */
    public function read(int $max): string
    {
        if ($this->zip !== null) {
            $content = $this->zip->getFromIndex($this->index, $max);

            return $content === false ? '' : $content;
        }

        $take = min($max, $this->left);
        $content = $take > 0 ? (string) gzread($this->tar, $take) : '';
        $this->left -= strlen($content);

        return $content;
    }

    public function close(): void
    {
        $this->zip?->close();

        if ($this->tar !== null) {
            gzclose($this->tar);
        }

        $this->zip = $this->tar = null;
    }

    private function zipEntries(): Generator
    {
        for ($this->index = 0; $this->index < $this->zip->numFiles; $this->index++) {
            $stat = $this->zip->statIndex($this->index);

            if ($stat === false) {
                throw new RuntimeException('The zip archive is damaged.');
            }

            $type = str_ends_with($stat['name'], '/') ? ArchiveEntry::DIRECTORY : ArchiveEntry::FILE;
            $target = null;

            if ($this->zip->getExternalAttributesIndex($this->index, $system, $attributes) && $system === ZipArchive::OPSYS_UNIX) {
                $kind = ($attributes >> 16) & 0170000;

                if ($kind === 0120000) {
                    $type = ArchiveEntry::LINK;
                    $target = (string) $this->zip->getFromIndex($this->index, 4096);
                } elseif ($kind !== 0 && $kind !== 0100000 && $kind !== 0040000) {
                    $type = ArchiveEntry::OTHER;
                }
            }

            yield new ArchiveEntry($stat['name'], (int) $stat['size'], $type, $target);
        }
    }

    private function tarEntries(): Generator
    {
        $longName = $longLink = null;
        $pax = [];

        while (true) {
            $this->skip($this->left + $this->padding);
            $this->left = $this->padding = 0;

            $header = (string) gzread($this->tar, 512);

            if (strlen($header) < 512 || trim($header, "\0") === '') {
                return;
            }

            $size = $this->octal(substr($header, 124, 12));
            $flag = $header[156];
            $name = rtrim(substr($header, 0, 100), "\0");
            $link = rtrim(substr($header, 157, 100), "\0");

            if (substr($header, 257, 5) === 'ustar' && ($prefix = rtrim(substr($header, 345, 155), "\0")) !== '') {
                $name = $prefix.'/'.$name;
            }

            $this->left = $size;
            $this->padding = (512 - ($size % 512)) % 512;

            // Records that only describe the entry that follows them.
            if ($flag === 'L' || $flag === 'K' || $flag === 'x' || $flag === 'g') {
                $data = $this->read(min($size, 1024 * 1024));

                if ($flag === 'L') {
                    $longName = rtrim($data, "\0");
                } elseif ($flag === 'K') {
                    $longLink = rtrim($data, "\0");
                } elseif ($flag === 'x') {
                    $pax = $this->pax($data);
                }

                continue;
            }

            $name = $pax['path'] ?? $longName ?? $name;
            $link = $pax['linkpath'] ?? $longLink ?? $link;

            if (isset($pax['size']) && ctype_digit($pax['size'])) {
                $size = $this->left = (int) $pax['size'];
                $this->padding = (512 - ($size % 512)) % 512;
            }

            $longName = $longLink = null;
            $pax = [];

            $type = match ($flag) {
                '0', "\0", '7' => str_ends_with($name, '/') ? ArchiveEntry::DIRECTORY : ArchiveEntry::FILE,
                '5' => ArchiveEntry::DIRECTORY,
                '1', '2' => ArchiveEntry::LINK,
                default => ArchiveEntry::OTHER,
            };

            yield new ArchiveEntry($name, $type === ArchiveEntry::FILE ? $size : 0, $type, $type === ArchiveEntry::LINK ? $link : null);
        }
    }

    private function skip(int $bytes): void
    {
        while ($bytes > 0) {
            $chunk = gzread($this->tar, min($bytes, 1024 * 1024));

            if ($chunk === false || $chunk === '') {
                throw new RuntimeException('The archive ends in the middle of a file.');
            }

            $bytes -= strlen($chunk);
        }
    }

    private function octal(string $field): int
    {
        if ($field !== '' && (ord($field[0]) & 0x80) !== 0) {
            throw new RuntimeException('The archive holds a file larger than this server reads.');
        }

        return (int) octdec(trim($field, " \0"));
    }

    /**
     * @return array<string, string>
     */
    private function pax(string $data): array
    {
        $records = [];

        while (preg_match('/^(\d+) ([^=]+)=/', $data, $m) === 1 && (int) $m[1] > strlen($m[0])) {
            $records[$m[2]] = rtrim(substr($data, strlen($m[0]), (int) $m[1] - strlen($m[0])), "\n");
            $data = substr($data, (int) $m[1]);
        }

        return $records;
    }
}
