<?php

namespace App\Services\Git;

use Symfony\Component\Process\Process;

/**
 * Read and write access to one bare repository through the git command line.
 *
 * Every command is run with an argument list (never through a shell), and
 * revisions and paths that come from a URL are validated before use.
 */
final class GitRepository
{
    private const ZERO = '0000000000000000000000000000000000000000';

    /** Commit, author, address, date and subject, for git log. */
    private const COMMIT = '%H%x1f%an%x1f%ae%x1f%ct%x1f%s';

    public function __construct(public readonly string $path) {}

    /**
     * Create an empty bare repository.
     */
    public static function init(string $path, string $defaultBranch = 'main'): self
    {
        if (! is_dir(dirname($path)) && ! mkdir(dirname($path), 0775, true) && ! is_dir(dirname($path))) {
            throw new GitException('Cannot create the repository directory.');
        }

        $process = new Process([self::binary(), 'init', '--quiet', '--bare', '--initial-branch='.$defaultBranch, $path]);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new GitException(trim($process->getErrorOutput()) ?: 'git init failed.');
        }

        return new self($path);
    }

    public function exists(): bool
    {
        return is_file($this->path.'/HEAD');
    }

    /**
     * @return list<string>
     */
    public function branches(): array
    {
        $refs = array_filter(explode("\n", $this->run(['for-each-ref', '--format=%(refname)', 'refs/heads'])));

        return array_values(array_map(fn (string $ref) => substr($ref, strlen('refs/heads/')), $refs));
    }

    /**
     * Every branch and tag with the commit it points to, keyed by full ref
     * name ("refs/heads/main", "refs/tags/v1.2.0"). An annotated tag gives
     * the commit it marks, not the tag object.
     *
     * @return array<string, string>
     */
    public function refs(): array
    {
        $format = '%(if)%(*objectname)%(then)%(*objectname)%(else)%(objectname)%(end) %(objecttype) %(*objecttype) %(refname)';
        $refs = [];

        foreach (array_filter(explode("\n", $this->tryRun(['for-each-ref', '--format='.$format, 'refs/heads', 'refs/tags']) ?? '')) as $line) {
            $parts = explode(' ', $line, 4);

            // A tag may point to a tree or a blob: only commits can be run.
            if (count($parts) === 4 && ($parts[1] === 'commit' || $parts[2] === 'commit')) {
                $refs[$parts[3]] = $parts[0];
            }
        }

        return $refs;
    }

    /**
     * Every branch and tag with the object it points to, as Git stores it: an
     * annotated tag gives the tag. Two repositories with the same answer hold
     * the same history.
     *
     * @return array<string, string>
     */
    public function heads(): array
    {
        return self::parseHeads($this->run(['for-each-ref', '--format=%(objectname) %(refname)', 'refs/heads', 'refs/tags']));
    }

    /**
     * Write every branch, every tag and their history into one file, which
     * "git clone" opens like a repository. A push that arrives meanwhile is
     * in it as a whole or not at all.
     *
     * @return array<string, string> what is in the file, as heads() gives it
     */
    public function bundle(string $file): array
    {
        $head = $this->headBranch();
        // With HEAD in it, a clone of the file checks the default branch out
        $with = $head !== null && in_array($head, $this->branches(), true) ? ['HEAD'] : [];
        $this->run(['bundle', 'create', '--quiet', $file, '--branches', '--tags', '--glob=refs/hub/pulls', ...$with], timeout: null);

        return self::bundled($file);
    }

    /**
     * @return array<string, string>
     */
    public static function bundled(string $file): array
    {
        $process = new Process([self::binary(), 'bundle', 'list-heads', $file], null, ['LC_ALL' => 'C']);
        $process->mustRun();

        return self::parseHeads(trim($process->getOutput()));
    }

    /**
     * Make the branches and the tags what they are in a file written by
     * bundle(), in one step. What they are now is kept under "refs/hub/$keep",
     * where a clone does not look and Git does not clean up.
     */
    public function restore(string $file, ?string $head, ?string $keep = null): void
    {
        if ($keep !== null && ($now = $this->heads()) !== []) {
            $lines = array_map(fn (string $ref, string $object) => 'create refs/hub/'.$keep.'/'.substr($ref, 5).' '.$object, array_keys($now), $now);
            $this->run(['update-ref', '--stdin'], input: implode("\n", $lines)."\n");
        }

        $this->run(['fetch', '--quiet', '--no-tags', '--prune', '--atomic', $file, '+refs/heads/*:refs/heads/*', '+refs/tags/*:refs/tags/*'], timeout: null);

        // The commits of the pull requests, without taking away the ones of today
        $this->run(['fetch', '--quiet', '--no-tags', $file, '+refs/hub/pulls/*:refs/hub/pulls/*'], timeout: null);

        if ($head !== null && in_array($head, $this->branches(), true)) {
            $this->run(['symbolic-ref', 'HEAD', 'refs/heads/'.$head]);
        }

        $this->ensureHead();
    }

    /**
     * @return array<string, string>
     */
    private static function parseHeads(string $lines): array
    {
        $heads = [];

        foreach (array_filter(explode("\n", $lines)) as $line) {
            [$object, $ref] = explode(' ', $line, 2);

            if (str_starts_with($ref, 'refs/heads/') || str_starts_with($ref, 'refs/tags/')) {
                $heads[$ref] = $object;
            }
        }

        ksort($heads);

        return $heads;
    }

    /**
     * A repository without any branch has no commits to show.
     */
    public function isEmpty(): bool
    {
        return $this->branches() === [];
    }

    public function headBranch(): ?string
    {
        $ref = $this->tryRun(['symbolic-ref', '--quiet', 'HEAD']);

        return $ref !== null && str_starts_with($ref, 'refs/heads/') ? substr($ref, strlen('refs/heads/')) : null;
    }

    /**
     * Point HEAD at a branch that exists. After the first push, HEAD may still
     * name a branch nobody pushed.
     */
    public function ensureHead(): ?string
    {
        $branches = $this->branches();
        $head = $this->headBranch();

        if ($branches === [] || ($head !== null && in_array($head, $branches, true))) {
            return $head;
        }

        $pick = in_array('main', $branches, true) ? 'main' : (in_array('master', $branches, true) ? 'master' : $branches[0]);
        $this->run(['symbolic-ref', 'HEAD', 'refs/heads/'.$pick]);

        return $pick;
    }

    /** Make a branch that exists the one a clone checks out. */
    public function setHead(string $branch): void
    {
        $this->run(['symbolic-ref', 'HEAD', 'refs/heads/'.$branch]);
    }

    public static function isValidBranchName(string $name): bool
    {
        if ($name === '' || $name[0] === '-' || strlen($name) > 200 || ! self::isSafeRevision($name)) {
            return false;
        }

        $process = new Process([self::binary(), 'check-ref-format', '--branch', $name]);
        $process->run();

        return $process->isSuccessful();
    }

    /**
     * Turn a branch, tag or commit id into a full commit id.
     */
    public function resolveCommit(string $revision): ?string
    {
        if (! self::isSafeRevision($revision)) {
            return null;
        }

        foreach (['refs/heads/'.$revision, 'refs/tags/'.$revision, $revision] as $candidate) {
            $sha = $this->tryRun(['rev-parse', '--verify', '--quiet', $candidate.'^{commit}']);

            if ($sha !== null && preg_match('/^[0-9a-f]{40,64}$/', $sha) === 1) {
                return $sha;
            }
        }

        return null;
    }

    /**
     * Clean a path from a URL. Returns null for anything that is not a plain
     * relative path inside the repository.
     */
    public static function normalizePath(string $path): ?string
    {
        $path = trim($path, '/');

        if ($path === '') {
            return '';
        }

        if (str_contains($path, "\0") || str_contains($path, '\\') || strlen($path) > 4096) {
            return null;
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..' || strtolower($segment) === '.git') {
                return null;
            }
        }

        return $path;
    }

    /**
     * List a directory. Returns null when the path is not a directory.
     *
     * @return list<array{name: string, path: string, type: string, mode: string, sha: string, size: int|null}>|null
     */
    public function tree(string $commit, string $path = ''): ?array
    {
        $out = $this->tryRun(['ls-tree', '-z', '-l', $path === '' ? $commit.'^{tree}' : $commit.':'.$path], trim: false);

        if ($out === null) {
            return null;
        }

        $entries = [];

        foreach (explode("\0", rtrim($out, "\0")) as $record) {
            if (preg_match('/^(\d{6}) (\w+) ([0-9a-f]+) +(\S+)\t(.*)$/s', $record, $m) !== 1) {
                continue;
            }

            $name = mb_scrub($m[5], 'UTF-8');

            $entries[] = [
                'name' => $name,
                'path' => ($path === '' ? '' : $path.'/').$name,
                'type' => $m[2],
                'mode' => $m[1],
                'sha' => $m[3],
                'size' => $m[4] === '-' ? null : (int) $m[4],
            ];
        }

        usort($entries, fn (array $a, array $b) => [$a['type'] !== 'tree', strtolower($a['name'])] <=> [$b['type'] !== 'tree', strtolower($b['name'])]);

        return $entries;
    }

    /**
     * Every file of a commit, whatever directory it is in. Links and
     * submodules are not files.
     *
     * @return array<string, array{sha: string, size: int}> by path
     */
    public function files(string $commit): array
    {
        $files = [];

        foreach (explode("\0", $this->run(['ls-tree', '-r', '-z', '-l', $commit.'^{tree}'], trim: false)) as $record) {
            if (preg_match('/^100\d{3} blob ([0-9a-f]+) +(\d+)\t(.+)$/s', $record, $m) === 1) {
                $files[mb_scrub($m[3], 'UTF-8')] = ['sha' => $m[1], 'size' => (int) $m[2]];
            }
        }

        return $files;
    }

    /**
     * Read many files with one Git process, one after the other.
     *
     * @param  array<string, string>  $files  the id of each, by path
     * @param  callable(string, string): void  $each  path, contents
     */
    public function contents(array $files, callable $each): void
    {
        if ($files === []) {
            return;
        }

        $process = $this->process(['cat-file', '--batch'], input: implode("\n", $files)."\n");
        $process->setTimeout(600);
        $process->start();
        $paths = array_keys($files);
        $buffer = '';
        $size = null;

        foreach ($process->getIterator(Process::ITER_SKIP_ERR) as $chunk) {
            $buffer .= $chunk;

            // Each file is a line with its id, its type and its size, then as many bytes and a line feed
            while ($paths !== []) {
                if ($size === null) {
                    if (($end = strpos($buffer, "\n")) === false) {
                        break;
                    }

                    $size = (int) (explode(' ', substr($buffer, 0, $end))[2] ?? 0);
                    $buffer = substr($buffer, $end + 1);
                }

                if (strlen($buffer) < $size + 1) {
                    break;
                }

                $each(array_shift($paths), substr($buffer, 0, $size));
                $buffer = substr($buffer, $size + 1);
                $size = null;
            }
        }
    }

    /**
     * Read a file. The content is null when the file is binary or larger
     * than the limit. Returns null when the path is not a file.
     *
     * @return array{sha: string, size: int, content: string|null, binary: bool, too_large: bool}|null
     */
    public function blob(string $commit, string $path, ?int $maxBytes = null): ?array
    {
        $sha = $this->tryRun(['rev-parse', '--verify', '--quiet', $commit.':'.$path]);

        if ($sha === null || $this->tryRun(['cat-file', '-t', $sha]) !== 'blob') {
            return null;
        }

        $size = (int) $this->run(['cat-file', '-s', $sha]);

        if ($size > ($maxBytes ?? (int) config('hub.max_blob_bytes'))) {
            return ['sha' => $sha, 'size' => $size, 'content' => null, 'binary' => false, 'too_large' => true];
        }

        $content = $this->run(['cat-file', 'blob', $sha], trim: false);
        $binary = str_contains(substr($content, 0, 8000), "\0") || ! mb_check_encoding($content, 'UTF-8');

        return ['sha' => $sha, 'size' => $size, 'content' => $binary ? null : $content, 'binary' => $binary, 'too_large' => false];
    }

    /**
     * The most recent commit that touched a path (or the commit itself for the root).
     *
     * @return array{sha: string, short: string, author_name: string, author_email: string, date: int, subject: string}|null
     */
    public function lastCommit(string $commit, string $path = ''): ?array
    {
        $args = ['--literal-pathspecs', 'log', '-1', '--format='.self::COMMIT, $commit];

        if ($path !== '') {
            array_push($args, '--', $path);
        }

        $out = $this->tryRun($args);

        return $out === null ? null : self::parseCommit($out);
    }

    /**
     * One line of git log in the format of COMMIT.
     *
     * @return array{sha: string, short: string, author_name: string, author_email: string, date: int, subject: string}|null
     */
    private static function parseCommit(string $line): ?array
    {
        $parts = explode("\x1f", $line);

        if (count($parts) !== 5) {
            return null;
        }

        return [
            'sha' => $parts[0],
            'short' => substr($parts[0], 0, 7),
            'author_name' => mb_scrub($parts[1], 'UTF-8'),
            'author_email' => mb_scrub($parts[2], 'UTF-8'),
            'date' => (int) $parts[3],
            'subject' => mb_scrub($parts[4], 'UTF-8'),
        ];
    }

    /**
     * Every branch with its last commit, or every tag with the commit it
     * marks, in one call however many there are.
     *
     * @param  'heads'|'tags'  $kind
     * @return list<array{name: string, sha: string, author_name: string|null, date: int, subject: string}>
     */
    public function refList(string $kind): array
    {
        // An annotated tag gives the commit it marks, and its own message and date.
        $format = '%(refname)%1f%(if)%(*objectname)%(then)%(*objectname)%(else)%(objectname)%(end)%1f%(authorname)%1f%(creatordate:unix)%1f%(contents:subject)';
        $list = [];

        foreach (array_filter(explode("\n", $this->run(['for-each-ref', '--sort=-creatordate', '--format='.$format, 'refs/'.$kind]))) as $line) {
            $parts = explode("\x1f", $line);

            if (count($parts) === 5) {
                $list[] = [
                    'name' => mb_scrub(substr($parts[0], strlen('refs/'.$kind.'/')), 'UTF-8'),
                    'sha' => $parts[1],
                    'author_name' => $parts[2] === '' ? null : mb_scrub($parts[2], 'UTF-8'),
                    'date' => (int) $parts[3],
                    'subject' => mb_scrub($parts[4], 'UTF-8'),
                ];
            }
        }

        return $list;
    }

    /**
     * The history from a commit back, the newest first.
     *
     * @return list<array{sha: string, short: string, author_name: string, author_email: string, date: int, subject: string}>
     */
    public function commits(string $commit, int $limit, int $skip = 0): array
    {
        $out = $this->run(['log', '--max-count='.$limit, '--skip='.$skip, '--format='.self::COMMIT, $commit]);

        return array_values(array_filter(array_map(self::parseCommit(...), explode("\n", $out))));
    }

    /**
     * Whether a commit has another one in its history: false after a push that
     * took commits away.
     */
    public function contains(string $commit, string $older): bool
    {
        return $this->tryRun(['merge-base', '--is-ancestor', $older, $commit]) !== null;
    }

    /**
     * A process that writes a ZIP of the commit to its output. Start it and
     * stream the output; nothing is buffered here.
     */
    public function archive(string $commit, string $prefix): Process
    {
        return $this->process(['archive', '--format=zip', '--prefix='.$prefix.'/', $commit])->setTimeout(600);
    }

    /**
     * Commit one file on top of a parent commit without a working tree.
     *
     * With $newBranch the branch must not exist yet. Otherwise the branch
     * must still point at $parent, so a concurrent push is never overwritten.
     */
    public function commitFile(
        string $branch,
        ?string $parent,
        string $path,
        string $content,
        string $message,
        string $authorName,
        string $authorEmail,
        bool $newBranch = false,
    ): string {
        $index = sys_get_temp_dir().'/hub-index-'.bin2hex(random_bytes(12));
        $env = ['GIT_INDEX_FILE' => $index];

        try {
            $mode = '100644';

            if ($parent !== null) {
                $this->run(['read-tree', $parent], $env);
                $mode = $this->fileMode($parent, $path) ?? $mode;
            }

            $blob = $this->run(['hash-object', '-w', '--stdin'], input: $content);
            $this->run(['update-index', '--add', '--cacheinfo', $mode.','.$blob.','.$path], $env);
            $tree = $this->run(['write-tree'], $env);

            if ($parent !== null && $tree === $this->run(['rev-parse', $parent.'^{tree}'])) {
                throw new GitException('Nothing changed in this file.');
            }

            $args = ['commit-tree', $tree, '-m', $message];

            if ($parent !== null) {
                array_push($args, '-p', $parent);
            }

            $commit = $this->run($args, [
                'GIT_AUTHOR_NAME' => $authorName,
                'GIT_AUTHOR_EMAIL' => $authorEmail,
                'GIT_COMMITTER_NAME' => $authorName,
                'GIT_COMMITTER_EMAIL' => $authorEmail,
            ]);

            $expected = $newBranch || $parent === null ? self::ZERO : $parent;
            $moved = $this->tryRun(['update-ref', 'refs/heads/'.$branch, $commit, $expected]);

            if ($moved === null) {
                throw new GitException($newBranch ? 'A branch with this name already exists.' : 'The branch changed while you were editing. Reload the file and try again.');
            }

            return $commit;
        } finally {
            @unlink($index);
            @unlink($index.'.lock');
        }
    }

    /** The commit of a branch, and of nothing else with that name. */
    public function branchCommit(string $branch): ?string
    {
        return self::isSafeRevision($branch) ? $this->tryRun(['rev-parse', '--verify', '--quiet', 'refs/heads/'.$branch.'^{commit}']) ?: null : null;
    }

    /** Where the history of two commits parted, or null when they have nothing in common. */
    public function mergeBase(string $one, string $other): ?string
    {
        return $this->tryRun(['merge-base', $one, $other]) ?: null;
    }

    /**
     * What putting $source into $target would give, without touching a branch.
     *
     * @return array{tree: string|null, conflicts: list<string>} no tree when there are conflicts
     */
    public function mergeTree(string $target, string $source): array
    {
        $process = $this->process(['merge-tree', '--write-tree', '--name-only', '--no-messages', '-z', $target, $source]);
        $process->run();
        $parts = array_values(array_filter(explode("\0", $process->getOutput()), fn (string $part) => $part !== ''));

        // 1 is a conflict; anything else is Git that could not do it
        if (! in_array($process->getExitCode(), [0, 1], true) || $parts === []) {
            throw new GitException(trim($process->getErrorOutput()) ?: 'git merge-tree failed.');
        }

        return $process->isSuccessful() ? ['tree' => $parts[0], 'conflicts' => []] : ['tree' => null, 'conflicts' => array_values(array_unique(array_slice($parts, 1)))];
    }

    /**
     * Write a commit with a tree that is there already.
     *
     * @param  list<string>  $parents
     * @param  array{name: string, email: string}  $author
     * @param  array{name: string, email: string}  $committer
     */
    public function commitTree(string $tree, array $parents, string $message, array $author, array $committer): string
    {
        $args = ['commit-tree', $tree];

        foreach ($parents as $parent) {
            array_push($args, '-p', $parent);
        }

        return $this->run($args, [
            'GIT_AUTHOR_NAME' => $author['name'], 'GIT_AUTHOR_EMAIL' => $author['email'],
            'GIT_COMMITTER_NAME' => $committer['name'], 'GIT_COMMITTER_EMAIL' => $committer['email'],
        ], $message."\n");
    }

    /** Move a ref, only if it is where we think it is. An empty $from is a ref that is not there. */
    public function moveRef(string $ref, string $to, ?string $from): bool
    {
        return $this->tryRun(['update-ref', $ref, $to, $from ?? self::ZERO]) !== null;
    }

    /** Point one of Hub's own refs somewhere, wherever it was. */
    public function keepRef(string $ref, string $commit): void
    {
        $this->run(['update-ref', 'refs/hub/'.$ref, $commit]);
    }

    public function deleteBranch(string $branch, string $from): bool
    {
        return $this->tryRun(['update-ref', '-d', 'refs/heads/'.$branch, $from]) !== null;
    }

    /**
     * The commits that are in one history and not in the other, newest first.
     *
     * @return list<array{sha: string, short: string, author_name: string, author_email: string, date: int, subject: string}>
     */
    public function commitsBetween(string $base, string $head, int $limit): array
    {
        $out = $this->run(['log', '--max-count='.$limit, '--format='.self::COMMIT, $base.'..'.$head]);

        return array_values(array_filter(array_map(self::parseCommit(...), explode("\n", $out))));
    }

    public function countBetween(string $base, string $head): int
    {
        return (int) $this->tryRun(['rev-list', '--count', $base.'..'.$head]);
    }

    /** The whole message of a commit. */
    public function message(string $commit): string
    {
        return $this->run(['log', '-1', '--format=%B', $commit]);
    }

    /** The first parent of a commit, or the empty tree for the first commit of all. */
    public function parentOf(string $commit): string
    {
        return $this->tryRun(['rev-parse', '--verify', '--quiet', $commit.'^1']) ?: $this->run(['hash-object', '-t', 'tree', '--stdin'], input: '');
    }

    /** The id of a file in a commit: two commits with the same one have the same file. */
    public function blobId(string $commit, string $path): ?string
    {
        return $this->tryRun(['rev-parse', '--verify', '--quiet', $commit.':'.$path]) ?: null;
    }

    /** The files that differ, with the lines added and taken away, as Diff reads them. */
    public function numstat(string $from, string $to): string
    {
        return $this->run(['diff', '--no-ext-diff', '--no-textconv', '-M', '--numstat', '-z', $from, $to], trim: false);
    }

    /**
     * The differences as text, at most this many bytes of them.
     *
     * @param  list<string>  $paths  only these files; for a renamed one, both its names
     * @return array{0: string, 1: bool} the text, and whether it is all there
     */
    public function patch(string $from, string $to, int $bytes, int $context = 3, array $paths = []): array
    {
        $process = $this->process([
            '-c', 'core.quotePath=false', 'diff', '--no-ext-diff', '--no-textconv', '--no-color', '-M', '-U'.$context,
            '--src-prefix=a/', '--dst-prefix=b/', $from, $to, ...($paths === [] ? [] : ['--', ...array_map(fn (string $path) => ':(literal)'.$path, $paths)]),
        ]);
        $process->start();
        $text = '';

        foreach ($process->getIterator(Process::ITER_SKIP_ERR) as $chunk) {
            $text .= $chunk;

            if (strlen($text) > $bytes) {
                $process->stop(0);

                return [substr($text, 0, $bytes), false];
            }
        }

        if (! $process->isSuccessful()) {
            throw new GitException(trim($process->getErrorOutput()) ?: 'git diff failed.');
        }

        return [$text, true];
    }

    /**
     * The mode of a file in a commit, so executables stay executable after an edit.
     */
    private function fileMode(string $commit, string $path): ?string
    {
        $directory = str_contains($path, '/') ? substr($path, 0, strrpos($path, '/')) : '';

        foreach ($this->tree($commit, $directory) ?? [] as $entry) {
            if ($entry['path'] === $path && $entry['type'] === 'blob') {
                return $entry['mode'];
            }
        }

        return null;
    }

    /**
     * Characters that are never part of a branch or tag name but mean
     * something in git's revision syntax.
     */
    private static function isSafeRevision(string $revision): bool
    {
        return $revision !== ''
            && $revision[0] !== '-'
            && strlen($revision) <= 255
            && preg_match('/[\x00-\x20\x7f~^:?*\[\\\\]/', $revision) !== 1
            && ! str_contains($revision, '..')
            && ! str_contains($revision, '@{');
    }

    private static function binary(): string
    {
        return (string) config('hub.git_binary', 'git');
    }

    /**
     * @param  list<string>  $args
     * @param  array<string, string>  $env
     */
    private function process(array $args, array $env = [], ?string $input = null): Process
    {
        $process = new Process([self::binary(), '--git-dir', $this->path, ...$args], null, $env + ['GIT_TERMINAL_PROMPT' => '0', 'LC_ALL' => 'C']);
        $process->setTimeout(120);

        if ($input !== null) {
            $process->setInput($input);
        }

        return $process;
    }

    /**
     * @param  list<string>  $args
     * @param  array<string, string>  $env
     */
    private function run(array $args, array $env = [], ?string $input = null, bool $trim = true, ?float $timeout = 120): string
    {
        $process = $this->process($args, $env, $input);
        $process->setTimeout($timeout);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new GitException(trim($process->getErrorOutput()) ?: 'git '.$args[0].' failed.');
        }

        return $trim ? trim($process->getOutput()) : $process->getOutput();
    }

    /**
     * @param  list<string>  $args
     */
    private function tryRun(array $args, bool $trim = true): ?string
    {
        $process = $this->process($args);
        $process->run();

        if (! $process->isSuccessful()) {
            return null;
        }

        return $trim ? trim($process->getOutput()) : $process->getOutput();
    }
}
