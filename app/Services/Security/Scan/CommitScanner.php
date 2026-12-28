<?php

namespace App\Services\Security\Scan;

use App\Enums\Ecosystem;
use App\Enums\FindingKind;
use App\Services\Git\GitRepository;
use App\Services\Packages\Severity;
use App\Services\Packages\UpstreamException;

/**
 * Reads the files of one commit and says what is wrong in them: secrets,
 * risky lines, dependencies with a known vulnerability. Nothing of the
 * repository is run, and nothing is written to disk.
 */
final class CommitScanner
{
    private const FILES = 30000;

    private const FILE_BYTES = 1024 * 1024;

    private const TOTAL_BYTES = 300 * 1024 * 1024;

    /** After this many nobody reads the list: it is a repository to talk about. */
    private const FINDINGS = 1000;

    /** What is copied from others, or built: not a place where people write. */
    private const SKIP = '~(?:^|/)(?:vendor|node_modules|bower_components|\.yarn|\.git)/|^public/(?:build|vendor|js|css)/|\.min\.(?:js|css)$|\.(?:map|lock|svg|png|jpe?g|gif|webp|avif|ico|pdf|zip|gz|tar|phar|woff2?|ttf|otf|eot|mp[34]|mov|webm|sqlite|snap)$~i';

    /** Where code only pretends: a risky line is what the test is about. */
    private const TESTS = '~(?:^|/)(?:tests?|spec|specs|__tests__|stubs|fixtures)/|\.(?:test|spec)\.[jt]sx?$~i';

    /** @var list<array<string, mixed>> */
    private array $findings = [];

    private ?string $remark = null;

    public function __construct(private readonly KnownVulnerabilities $vulnerabilities) {}

    /**
     * @return array{findings: list<array<string, mixed>>, files: int, remark: string|null}
     */
    public function scan(GitRepository $git, string $commit): array
    {
        $this->findings = [];
        $this->remark = null;
        $read = [];
        $total = 0;

        foreach ($git->files($commit) as $path => ['sha' => $sha, 'size' => $size]) {
            $lock = in_array(basename($path), LockFile::NAMES, true) && preg_match('~(?:^|/)(?:vendor|node_modules)/~', $path) !== 1;

            if ($size === 0 || (! $lock && ($size > self::FILE_BYTES || preg_match(self::SKIP, $path) === 1)) || ($lock && $size > LockFile::LIMIT)) {
                continue;
            }

            if (count($read) >= self::FILES || ($total += $size) > self::TOTAL_BYTES) {
                $this->remark = 'There are too many files to read them all: Hub stopped at '.number_format(count($read)).'.';

                break;
            }

            $read[$path] = $sha;
        }

        $git->contents($read, function (string $path, string $contents) {
            if (in_array(basename($path), LockFile::NAMES, true)) {
                $this->dependencies($path, $contents);
            } elseif (! str_contains(substr($contents, 0, 8000), "\0")) {
                $this->lines($path, mb_scrub($contents, 'UTF-8'));
            }
        });

        usort($this->findings, fn (array $a, array $b) => [-Severity::rank($a['severity']), $a['path'], $a['line'] ?? 0] <=> [-Severity::rank($b['severity']), $b['path'], $b['line'] ?? 0]);

        if (count($this->findings) > self::FINDINGS) {
            $this->remark = 'There is more: Hub keeps the first '.self::FINDINGS.'.';
        }

        // The same line twice in a file is one thing to look at
        $findings = array_values(array_column(array_reverse(array_slice($this->findings, 0, self::FINDINGS)), null, 'fingerprint'));

        return ['findings' => array_reverse($findings), 'files' => count($read), 'remark' => $this->remark];
    }

    private function lines(string $path, string $contents): void
    {
        $lines = explode("\n", $contents);
        $secret = [];

        foreach ($lines as $i => $line) {
            foreach (SecretRules::in($line, $path) as ['rule' => $rule, 'title' => $title, 'found' => $found]) {
                $secret[$i + 1] = true;
                $this->add(FindingKind::Secret, $rule, 'critical', $title, $path, $i + 1, str_replace($found, SecretRules::mask($found), trim($line)), $found);
            }
        }

        if (preg_match('~(?:^|/)\.env(?:\.(?:production|prod|staging|live|local))?$~', $path) === 1 && preg_match('/^\s*\w*(?:KEY|SECRET|PASSWORD|TOKEN)\w*\s*=\s*["\']?[^\s"\'#]{4,}/m', $contents) === 1) {
            $this->add(FindingKind::Secret, 'env-file', 'high', 'The passwords of an application, in an .env file', $path, null, null, '');
        }

        $kind = CodeRules::kind($path);

        if ($kind === null || preg_match(self::TESTS, $path) === 1) {
            return;
        }

        foreach (CodeRules::in($kind, $lines) as ['rule' => $rule, 'severity' => $severity, 'title' => $title, 'line' => $line]) {
            // A key with a name of its own is said once, as a key
            if (! isset($secret[$line])) {
                $text = trim($lines[$line - 1]);
                $shown = $rule === 'written-password' ? preg_replace('~(["\'])([^"\']{3})[^"\']{9,}\1~', '$1$2••••••$1', $text) : ($rule === 'database-url' ? preg_replace('~(://[^\s:]+:)[^\s@]+@~', '$1••••••@', $text) : $text);
                $this->add(FindingKind::Code, $rule, $severity, $title, $path, $line, (string) $shown, $text);
            }
        }
    }

    private function dependencies(string $path, string $contents): void
    {
        if (! config('hub.security.advisories')) {
            return;
        }

        [$ecosystem, $packages] = LockFile::read($path, $contents) ?? [Ecosystem::Composer, []];

        try {
            $found = $this->vulnerabilities->in($ecosystem, $packages);
        } catch (UpstreamException $e) {
            $this->remark = 'The dependencies were not checked: '.$e->getMessage();

            return;
        }

        foreach ($found as $known) {
            // What only the people who develop install is a smaller problem
            $severity = $known['dev'] && $known['key'] !== 'malware' ? Severity::LEVELS[max(0, Severity::rank($known['severity']) - 1)] : $known['severity'];

            $this->findings[] = [
                'fingerprint' => sha1(implode('|', ['dependency', $path, $known['package'], $known['key']])), 'kind' => FindingKind::Dependency->value,
                'rule' => mb_substr($known['key'], 0, 100), 'severity' => $severity, 'title' => $known['title'], 'path' => $path, 'line' => null, 'excerpt' => null,
                'details' => ['ecosystem' => $ecosystem->value] + array_intersect_key($known, array_flip(['package', 'version', 'fixed', 'link', 'cve', 'dev'])),
            ];
        }
    }

    /** The line can move and stay the same finding: what it says is what counts. */
    private function add(FindingKind $kind, string $rule, string $severity, string $title, string $path, ?int $line, ?string $excerpt, string $what): void
    {
        $this->findings[] = [
            'fingerprint' => sha1(implode('|', [$kind->value, $rule, $path, $what])), 'kind' => $kind->value, 'rule' => $rule, 'severity' => $severity, 'title' => $title,
            'path' => $path, 'line' => $line, 'excerpt' => $excerpt === null ? null : mb_substr($excerpt, 0, 300), 'details' => null,
        ];
    }

    /** Whether something could not be checked, so that what is missing is not taken for fixed. */
    public static function skippedDependencies(?string $remark): bool
    {
        return $remark !== null && str_starts_with($remark, 'The dependencies');
    }
}
