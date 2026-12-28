<?php

namespace App\Services\Packages\Scan;

use App\Enums\Ecosystem;
use Throwable;

/**
 * Reads an archive before Hub serves it, without unpacking it and without
 * running anything in it, and reports what a dependency should not contain.
 */
final class Scanner
{
    /** Grows when the rules change, so that stored archives are read again. */
    public const VERSION = 1;

    /** How much of one file is read: enough for any source file a person wrote. */
    private const CODE_BYTES = 1536 * 1024;

    private const HEAD_BYTES = 4096;

    /**
     * @param  array{name?: string, version?: string, scripts?: bool|null}  $expect  What the registry says the archive is
     */
    public function scan(string $path, Ecosystem $ecosystem, array $expect = []): ScanResult
    {
        $result = new ScanResult;

        try {
            $reader = ArchiveReader::open($path);
        } catch (Throwable $e) {
            $result->add('archive.unreadable', 'critical', 'The archive cannot be read: '.$e->getMessage());

            return $result;
        }

        try {
            $this->read($reader, $ecosystem, $expect, $result);
        } catch (Throwable $e) {
            $result->add('archive.unreadable', 'critical', 'The archive cannot be read: '.$e->getMessage());
        } finally {
            $reader->close();
        }

        return $result;
    }

    /**
     * @param  array{name?: string, version?: string, scripts?: bool|null}  $expect
     */
    private function read(ArchiveReader $reader, Ecosystem $ecosystem, array $expect, ScanResult $result): void
    {
        $maxFiles = (int) config('hub.packages.max_files');
        $maxBytes = (int) config('hub.packages.max_unpacked_bytes');
        $manifestName = $ecosystem === Ecosystem::Npm ? 'package.json' : 'composer.json';
        $manifest = null;
        $root = null;

        foreach ($reader->entries() as $entry) {
            $result->files++;
            $result->bytes += $entry->size;

            if ($result->files > $maxFiles || $result->bytes > $maxBytes) {
                $result->add('archive.size', 'critical', 'Unpacks to more files or bytes than this server accepts');

                return;
            }

            $path = $entry->path;

            if ($path === '' || str_contains($path, "\0") || str_starts_with($path, '/') || str_contains($path, '\\') || preg_match('~(?:^|/)\.\.(?:/|$)~', $path) === 1) {
                $result->add('archive.path', 'critical', 'Names a file outside the directory it is unpacked into', $path);

                continue;
            }

            // Archives of both registries keep everything under one directory.
            $root ??= explode('/', $path, 2)[0];
            $relative = str_starts_with($path, $root.'/') ? substr($path, strlen($root) + 1) : $path;

            if ($entry->type === ArchiveEntry::LINK) {
                if ($this->escapes($path, (string) $entry->target)) {
                    $result->add('archive.link', 'high', 'Holds a link that points outside the package', $relative, null, $entry->target);
                }

                continue;
            }

            if ($entry->type !== ArchiveEntry::FILE || $entry->size === 0) {
                continue;
            }

            $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            $isManifest = $relative === $manifestName;
            $isAsset = in_array($extension, Rules::ASSETS, true);
            $head = $reader->read(self::HEAD_BYTES);
            $kind = $isAsset ? null : Rules::kind($path, $head);

            if ($kind === null && ! $isAsset && ! $isManifest) {
                if (Rules::isExecutable($head)) {
                    $result->add('file.executable', $ecosystem === Ecosystem::Npm ? 'low' : 'medium', 'Ships a compiled program', $relative);
                }

                continue;
            }

            $content = $head.($entry->size > strlen($head) ? $reader->read(self::CODE_BYTES - strlen($head)) : '');

            if ($isManifest) {
                $manifest = json_decode($content, true);
            } elseif ($isAsset) {
                if (preg_match('~<\?php\s~i', $content, $m, PREG_OFFSET_CAPTURE) === 1) {
                    $result->add('php.in-asset', 'critical', 'PHP code inside a picture or a font', $relative, null, substr($content, $m[0][1], 120));
                }
            } else {
                $this->inspect($kind, $content, $relative, $result);
            }
        }

        if ($result->files === 0) {
            $result->add('archive.unreadable', 'critical', 'The archive is empty');

            return;
        }

        $ecosystem === Ecosystem::Npm
            ? $this->npmManifest(is_array($manifest) ? $manifest : null, $expect, $result)
            : $this->composerManifest(is_array($manifest) ? $manifest : null, $result);
    }

    private function inspect(string $kind, string $content, string $file, ScanResult $result): void
    {
        foreach (Rules::content() as $rule) {
            if (! in_array($kind, $rule['on'], true)) {
                continue;
            }

            if (isset($rule['count'])) {
                if (preg_match_all($rule['pattern'], $content) >= $rule['count']) {
                    $result->add($rule['id'], $rule['severity'], $rule['title'], $file);
                }

                continue;
            }

            if (preg_match($rule['pattern'], $content, $m, PREG_OFFSET_CAPTURE) !== 1) {
                continue;
            }

            if (isset($rule['also']) && preg_match($rule['also'], $content) !== 1) {
                continue;
            }

            [$line, $excerpt] = $this->locate($content, $m[0][1]);
            $result->add($rule['id'], $rule['severity'], $rule['title'], $file, $line, $excerpt);
        }

        if ($kind === Rules::JS) {
            $families = array_keys(array_filter(Rules::secrets(), fn (string $pattern) => preg_match($pattern, $content) === 1));

            if (count($families) >= 3 && preg_match(Rules::NETWORK, $content) === 1) {
                $result->add('js.credential-theft', 'high', 'Reads several kinds of credentials and talks to the network', $file, null, implode(', ', $families));
            }
        }
    }

    /**
     * @param  array<string, mixed>|null  $manifest
     * @param  array{name?: string, version?: string, scripts?: bool|null}  $expect
     */
    private function npmManifest(?array $manifest, array $expect, ScanResult $result): void
    {
        if ($manifest === null) {
            $result->add('npm.no-manifest', 'high', 'Has no readable package.json');

            return;
        }

        foreach (['name', 'version'] as $field) {
            if (isset($expect[$field]) && ($manifest[$field] ?? null) !== $expect[$field]) {
                $result->add('npm.manifest-mismatch', 'high', "The archive says its {$field} is something else than the registry does", 'package.json', null, (string) json_encode($manifest[$field] ?? null));
            }
        }

        $hooks = array_filter(
            array_intersect_key(is_array($manifest['scripts'] ?? null) ? $manifest['scripts'] : [], array_flip(Rules::INSTALL_HOOKS)),
            fn ($command) => is_string($command) && trim($command) !== '',
        );

        foreach ($hooks as $hook => $command) {
            $result->add('npm.install-script', 'low', 'Runs a script when it is installed', 'package.json', null, $hook.': '.$command);

            if (preg_match(Rules::INSTALL_COMMAND, $command) === 1) {
                $result->add('npm.install-command', 'critical', 'Its install script downloads or decodes something and runs it', 'package.json', null, $hook.': '.$command);
            }
        }

        if ($hooks !== [] && ($expect['scripts'] ?? null) === false) {
            $result->add('npm.undeclared-script', 'high', 'Runs an install script that the registry does not declare', 'package.json', null, implode(', ', array_keys($hooks)));
        }
    }

    /**
     * @param  array<string, mixed>|null  $manifest
     */
    private function composerManifest(?array $manifest, ScanResult $result): void
    {
        if (($manifest['type'] ?? null) === 'composer-plugin') {
            $class = $manifest['extra']['class'] ?? null;

            $result->add('composer.plugin', 'low', 'A Composer plugin: it runs code while Composer works, once a project allows it', 'composer.json', null, is_string($class) ? $class : null);
        }
    }

    /**
     * Whether a link leaves the top directory of the archive.
     */
    private function escapes(string $from, string $target): bool
    {
        if ($target === '' || str_starts_with($target, '/') || str_contains($target, '\\') || preg_match('~^[A-Za-z]:~', $target) === 1) {
            return true;
        }

        $parts = explode('/', dirname($from));

        foreach (explode('/', $target) as $segment) {
            if ($segment === '..') {
                array_pop($parts);

                if ($parts === []) {
                    return true;
                }
            } elseif ($segment !== '' && $segment !== '.') {
                $parts[] = $segment;
            }
        }

        return false;
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function locate(string $content, int $offset): array
    {
        $start = strrpos(substr($content, 0, $offset), "\n");
        $start = $start === false ? 0 : $start + 1;
        $end = strpos($content, "\n", $offset);

        // A minified file is one line: show the neighbourhood, not the megabyte.
        $from = max($start, $offset - 60);

        return [substr_count($content, "\n", 0, $offset) + 1, substr($content, $from, min(($end === false ? strlen($content) : $end) - $from, 220))];
    }
}
