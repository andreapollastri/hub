<?php

namespace App\Services\Packages\Scan;

use App\Services\Packages\Severity;

final class ScanResult
{
    /** @var list<array{rule: string, severity: string, title: string, file: ?string, line: ?int, excerpt: ?string}> */
    public array $findings = [];

    public int $files = 0;

    public int $bytes = 0;

    /** @var array<string, int> */
    private array $perRule = [];

    public function add(string $rule, string $severity, string $title, ?string $file = null, ?int $line = null, ?string $excerpt = null): void
    {
        $this->perRule[$rule] = ($this->perRule[$rule] ?? 0) + 1;

        // The first few places say enough; a thousand lines would bury the others.
        if ($this->perRule[$rule] > 5 || count($this->findings) >= 100) {
            return;
        }

        if ($excerpt !== null) {
            $excerpt = mb_substr(trim((string) preg_replace('/[^\P{C}\t]+/u', ' ', mb_scrub($excerpt))), 0, 200);
        }

        $this->findings[] = ['rule' => $rule, 'severity' => $severity, 'title' => $title, 'file' => $file === null ? null : mb_substr(mb_scrub($file), 0, 500), 'line' => $line, 'excerpt' => $excerpt];
    }

    /**
     * The worst severity found, or null when the archive is clean.
     */
    public function risk(): ?string
    {
        return array_reduce($this->findings, fn (?string $worst, array $finding) => Severity::worst($worst, $finding['severity']), null);
    }

    public function has(string $rule): bool
    {
        return isset($this->perRule[$rule]);
    }
}
