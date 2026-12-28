<?php

namespace App\Services\Git;

/**
 * The differences between two commits, as the pages draw them: files, and in
 * each the blocks of lines that changed with some lines around.
 */
final class Diff
{
    /** What is read at most, and how many lines one file shows before it waits to be asked for. */
    private const MAX_BYTES = 3 * 1024 * 1024;

    private const MAX_FILES = 300;

    private const MAX_LINES = 800;

    private const MAX_LINE = 2000;

    /**
     * @param  string|null  $only  one file, with all of its lines
     * @return array{files: list<array<string, mixed>>, files_count: int, additions: int, deletions: int, cut: bool}
     */
    public static function between(GitRepository $git, string $from, string $to, ?string $only = null): array
    {
        $files = self::files($git, $from, $to);
        $total = [count($files), array_sum(array_column($files, 'additions')), array_sum(array_column($files, 'deletions'))];

        if ($only !== null) {
            $files = array_values(array_filter($files, fn (array $file) => $file['path'] === $only));
        }

        $shown = array_slice($files, 0, self::MAX_FILES);
        $paths = $only === null ? [] : array_values(array_unique(array_filter([$shown[0]['path'] ?? null, $shown[0]['old_path'] ?? null])));
        [$patches, $complete] = $shown === [] ? [[], true] : self::patches($git, $from, $to, $paths);

        foreach ($shown as $i => $file) {
            $patch = $patches[$file['path']] ?? null;
            $large = $only === null && $file['additions'] + $file['deletions'] > self::MAX_LINES;

            $shown[$i] += [
                'status' => $patch['status'] ?? ($file['old_path'] !== null ? 'renamed' : 'changed'),
                'mode' => $patch['mode'] ?? null,
                // Too long for a first look, or past what was read
                'large' => $large || ($patch === null && ! $complete),
                'hunks' => $large ? [] : ($patch['hunks'] ?? []),
            ];
        }

        return ['files' => $shown, 'files_count' => $total[0], 'additions' => $total[1], 'deletions' => $total[2], 'cut' => count($files) > count($shown)];
    }

    /**
     * @return list<array{path: string, old_path: string|null, additions: int, deletions: int, binary: bool}>
     */
    private static function files(GitRepository $git, string $from, string $to): array
    {
        $files = [];
        $parts = explode("\0", $git->numstat($from, $to));

        for ($i = 0; $i < count($parts) && $parts[$i] !== ''; $i++) {
            [$added, $deleted, $path] = array_pad(explode("\t", $parts[$i], 3), 3, '');
            $old = null;

            // A renamed file has no name here, and its two names after
            if ($path === '') {
                [$old, $path] = [$parts[$i + 1] ?? '', $parts[$i + 2] ?? ''];
                $i += 2;
            }

            $files[] = ['path' => mb_scrub($path, 'UTF-8'), 'old_path' => $old === null ? null : mb_scrub($old, 'UTF-8'), 'additions' => (int) $added, 'deletions' => (int) $deleted, 'binary' => $added === '-'];
        }

        return $files;
    }

    /**
     * @param  list<string>  $paths
     * @return array{0: array<string, array{status: string, mode: string|null, hunks: list<array<string, mixed>>}>, 1: bool}
     */
    private static function patches(GitRepository $git, string $from, string $to, array $paths): array
    {
        [$text, $complete] = $git->patch($from, $to, self::MAX_BYTES, paths: $paths);
        $sections = preg_split('/^(?=diff --git )/m', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        // The last one was cut in the middle
        if (! $complete) {
            array_pop($sections);
        }

        $patches = [];

        foreach ($sections as $section) {
            [$path, $patch] = self::section(explode("\n", rtrim($section, "\n")));

            if ($path !== null && $patch !== null) {
                $patches[mb_scrub($path, 'UTF-8')] = $patch;
            }
        }

        return [$patches, $complete];
    }

    /**
     * @param  list<string>  $lines
     * @return array{0: string|null, 1: array{status: string, mode: string|null, hunks: list<array<string, mixed>>}|null}
     */
    private static function section(array $lines): array
    {
        $path = null;
        $status = 'changed';
        $modes = [];
        $hunks = [];
        [$old, $new] = [0, 0];
        $count = count($lines);

        for ($i = 0; $i < $count; $i++) {
            $line = $lines[$i];

            if (str_starts_with($line, '@@ ')) {
                break;
            }

            match (true) {
                $i === 0 => $path = self::samePath(substr($line, strlen('diff --git '))),
                str_starts_with($line, 'new file mode') => $status = 'added',
                str_starts_with($line, 'deleted file mode') => $status = 'deleted',
                str_starts_with($line, 'rename to ') => [$status, $path] = ['renamed', self::unquote(substr($line, 10))],
                str_starts_with($line, '--- ') && $line !== '--- /dev/null' => $path = self::name(substr($line, 4)),
                str_starts_with($line, '+++ ') && $line !== '+++ /dev/null' => $path = self::name(substr($line, 4)),
                str_starts_with($line, 'old mode ') => $modes[0] = substr($line, 9),
                str_starts_with($line, 'new mode ') => $modes[1] = substr($line, 9),
                default => null,
            };
        }

        for (; $i < $count; $i++) {
            $line = $lines[$i];

            if (preg_match('/^@@ -(\d+)(?:,\d+)? \+(\d+)(?:,\d+)? @@ ?(.*)$/s', $line, $match) === 1) {
                [$old, $new] = [(int) $match[1], (int) $match[2]];
                $hunks[] = ['old' => $old, 'new' => $new, 'title' => self::text($match[3]), 'lines' => []];

                continue;
            }

            if ($hunks === [] || $line === '') {
                continue;
            }

            $text = self::text(substr($line, 1));
            $row = match ($line[0]) {
                '+' => ['+', null, $new++, $text],
                '-' => ['-', $old++, null, $text],
                ' ' => [' ', $old++, $new++, $text],
                default => null,
            };

            if ($row !== null) {
                $hunks[array_key_last($hunks)]['lines'][] = $row;
            }
        }

        return [$path, ['status' => $status, 'mode' => count($modes) === 2 ? $modes[0].' → '.$modes[1] : null, 'hunks' => $hunks]];
    }

    private static function text(string $line): string
    {
        return mb_strimwidth(mb_scrub(rtrim($line, "\r"), 'UTF-8'), 0, self::MAX_LINE, '…');
    }

    /** "a/app/User.php" of a --- or +++ line, which has a tab after a name with spaces. */
    private static function name(string $written): string
    {
        return substr(self::unquote(rtrim($written, "\t")), 2);
    }

    /** "a/x b/x": all there is about a binary file or a change of mode, with the same name twice. */
    private static function samePath(string $both): ?string
    {
        if (str_starts_with($both, '"')) {
            return preg_match('/^("(?:[^"\\\\]|\\\\.)*") /', $both, $match) === 1 ? self::name($match[1]) : null;
        }

        return substr($both, 2, intdiv(strlen($both) - 1, 2) - 2);
    }

    /** Git writes a name with quotes, tabs or backslashes as a string of C. */
    private static function unquote(string $name): string
    {
        return str_starts_with($name, '"') ? stripcslashes(substr($name, 1, -1)) : $name;
    }

    /**
     * Where a line of a file is now: null when it changed or is gone. Comments
     * on a diff follow their line this way from one push to the next.
     */
    public static function follow(GitRepository $git, string $from, string $to, string $path, int $line): ?int
    {
        $blob = $git->blobId($from, $path);

        if ($blob === null || $from === $to || $blob === $git->blobId($to, $path)) {
            return $blob === null ? null : $line;
        }

        if ($git->blobId($to, $path) === null) {
            return null;
        }

        [$text, $complete] = $git->patch($from, $to, self::MAX_BYTES, 0, [$path]);
        $shift = 0;

        foreach (preg_match_all('/^@@ -(\d+)(?:,(\d+))? \+(\d+)(?:,(\d+))? @@/m', $text, $hunks, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL) ? $hunks : [] as $hunk) {
            [$start, $removed, $added] = [(int) $hunk[1], (int) ($hunk[2] ?? 1), (int) ($hunk[4] ?? 1)];

            // With nothing removed, the new lines come after this one
            if ($start + ($removed === 0 ? 1 : 0) > $line) {
                break;
            }

            if ($removed > 0 && $line < $start + $removed) {
                return null;
            }

            $shift += $added - $removed;
        }

        return $complete ? $line + $shift : null;
    }
}
