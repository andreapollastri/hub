<?php

namespace App\Services\Pipelines;

use App\Models\PipelineNote;
use SimpleXMLElement;

/**
 * Reads what the tools of a step have to say, apart from their log.
 *
 * A step leaves its reports in the directory $HUB_REPORTS: test results in
 * the format of JUnit, which every test runner writes, and remarks about the
 * code in the one of Checkstyle, which PHPStan, Pint, PHP_CodeSniffer and
 * ESLint write. A line such as "::error file=app/Order.php,line=12::Message"
 * in the log says the same, as on GitHub.
 *
 * All of it was written by the code of the repository: it is read with
 * limits, and what cannot be read is left out.
 */
final class Reports
{
    /** Notes one step can leave: after that nobody reads them. */
    public const LIMIT = 100;

    /** @var array{total: int, failed: int, skipped: int, seconds: float}|null */
    public ?array $tests = null;

    /** @var list<array{kind: string, level: string, title: string|null, message: string, path: string|null, line: int|null}> */
    public array $notes = [];

    /**
     * @param  string  $workspace  where the files were for the tools: what they say before the path is dropped
     */
    public function __construct(private readonly string $workspace) {}

    /** @param  array<string, string>  $files  name => contents */
    public function files(array $files): self
    {
        foreach ($files as $contents) {
            $xml = $this->parse($contents);

            match ($xml?->getName()) {
                'testsuites', 'testsuite' => $this->junit($xml),
                'checkstyle' => $this->checkstyle($xml),
                default => null,
            };
        }

        return $this;
    }

    public function log(string $log): self
    {
        preg_match_all('/^[ \t]*::(error|warning|notice)(?: ([^\n]{0,1000}?))?::([^\n]{1,4000})$/m', $log, $found, PREG_SET_ORDER);

        foreach (array_slice($found, 0, self::LIMIT) as [, $level, $properties, $message]) {
            $about = [];

            foreach (explode(',', $properties) as $property) {
                [$key, $value] = array_pad(explode('=', $property, 2), 2, '');
                $about[trim($key)] = self::unescape($value);
            }

            $this->add(PipelineNote::CHECK, $level, $about['title'] ?? null, self::unescape($message), $about['file'] ?? null, (int) ($about['line'] ?? 0));
        }

        return $this;
    }

    /**
     * Checkpoint writes its findings in the log: a check that failed, then a
     * line for each place, "app/Order.php:12 — DB::raw(...) [hash]".
     */
    public function checkpoint(string $log): self
    {
        $level = $check = null;

        foreach (explode("\n", (string) preg_replace('/\e\[[\d;]*m/', '', $log)) as $line) {
            if (preg_match('/^\s+(PASS|WARN|FAIL)\s{2}(\S.{0,200})$/', $line, $m) === 1) {
                [$level, $check] = [['PASS' => null, 'WARN' => 'warning', 'FAIL' => 'error'][$m[1]], trim($m[2])];
            } elseif ($level !== null && preg_match('/^\s+⚑ (.{1,2000}?)(?: \[[0-9a-f]{12}\])?\s*$/u', $line, $m) === 1) {
                preg_match('/^([^\s:]+):(\d+) [—-] (.*)$/u', $m[1], $place);
                $this->add(PipelineNote::CHECK, $level, $check, $place[3] ?? $m[1], $place[1] ?? null, (int) ($place[2] ?? 0));
            }
        }

        return $this;
    }

    private function parse(string $contents): ?SimpleXMLElement
    {
        // No entities of its own: a report has no need of them
        if (trim($contents) === '' || preg_match('/<!(DOCTYPE|ENTITY)/i', $contents) === 1) {
            return null;
        }

        $quiet = libxml_use_internal_errors(true);

        try {
            return simplexml_load_string($contents, options: LIBXML_NONET | LIBXML_NOCDATA) ?: null;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($quiet);
        }
    }

    private function junit(SimpleXMLElement $xml): void
    {
        $this->tests ??= ['total' => 0, 'failed' => 0, 'skipped' => 0, 'seconds' => 0.0];

        foreach ($xml->xpath('//testcase') ?: [] as $case) {
            $this->tests['total']++;
            $this->tests['seconds'] += (float) $case['time'];

            if (isset($case->skipped)) {
                $this->tests['skipped']++;
            }

            $failure = $case->failure[0] ?? $case->error[0] ?? null;

            if ($failure === null) {
                continue;
            }

            $this->tests['failed']++;
            // Pest writes "tests/Feature/OrderTest.php::it refunds", PHPUnit the path and a line of its own
            $file = $this->path(explode('::', (string) $case['file'])[0]);
            $text = trim((string) $failure) ?: trim((string) $failure['message']);
            [$path, $line] = $this->whereItBroke($text, $file, (int) $case['line']);
            $class = str_replace('.', '\\', (string) ($case['class'] ?: $case['classname']));

            $this->add(PipelineNote::TEST, 'error', trim(class_basename($class).' › '.$case['name'], ' ›'), $this->withoutTrace($text), $path, $line);
        }

        $this->tests['seconds'] = round($this->tests['seconds'], 3);
    }

    private function checkstyle(SimpleXMLElement $xml): void
    {
        foreach ($xml->file as $file) {
            $whole = [];

            foreach ($file->error as $error) {
                $level = match ((string) $error['severity']) {
                    'error' => 'error', 'info', 'ignore' => 'notice', default => 'warning'
                };

                if ((int) $error['line'] > 0) {
                    $this->add(PipelineNote::CHECK, $level, null, (string) $error['message'], (string) $file['name'], (int) $error['line']);
                } else {
                    // Pint names one rule at a time, and no line: one note for the file is enough
                    $whole[$level][] = (string) preg_replace('/^Found violation\(s\) of type: /', '', (string) $error['message']);
                }
            }

            foreach ($whole as $level => $messages) {
                $this->add(PipelineNote::CHECK, $level, null, implode(', ', array_unique($messages)), (string) $file['name'], 0);
            }
        }
    }

    private function add(string $kind, string $level, ?string $title, string $message, ?string $path, int $line): void
    {
        $message = mb_strimwidth(trim($message), 0, 2000, '…');

        if ($message === '' || count($this->notes) >= self::LIMIT) {
            return;
        }

        $path = $path === null ? null : $this->path($path);
        $note = [
            'kind' => $kind, 'level' => $level,
            'title' => $title === null || trim($title) === '' ? null : mb_strimwidth(trim($title), 0, 250, '…'),
            'message' => $message, 'path' => $path, 'line' => $path !== null && $line > 0 ? $line : null,
        ];

        // A tool that prints its remarks and writes them to a report says them once
        if (! in_array($note, $this->notes, true)) {
            $this->notes[] = $note;
        }
    }

    /** A path of the repository, or null for what is outside of it. */
    private function path(string $path): ?string
    {
        $path = str_replace('\\', '/', trim($path));

        if (str_starts_with($path, $this->workspace.'/')) {
            $path = substr($path, strlen($this->workspace) + 1);
        }

        $path = (string) preg_replace('#^(\./)+#', '', $path);

        return $path === '' || $path[0] === '/' || strlen($path) > 1000 || in_array('..', explode('/', $path), true) ? null : $path;
    }

    /**
     * The line of the test that did not hold: the last one of the trace in
     * its file, or else in any file that is not a dependency.
     *
     * @return array{string|null, int}
     */
    private function whereItBroke(string $text, ?string $file, int $line): array
    {
        preg_match_all('~(?:^|[\s(])(/?[\w.@/-]+\.[a-z]{2,4}):(\d+)\b~m', $text, $found, PREG_SET_ORDER);
        $elsewhere = null;

        foreach (array_reverse($found) as [, $path, $number]) {
            $path = $this->path($path);

            if ($path !== null && $path === $file) {
                return [$path, (int) $number];
            }

            if ($path !== null && $elsewhere === null && preg_match('#^(vendor|node_modules)/#', $path) !== 1) {
                $elsewhere = [$path, (int) $number];
            }
        }

        return $file !== null ? [$file, $line] : ($elsewhere ?? [null, 0]);
    }

    /** Without the name of the test, which is the title, and the files at the end, which are the place. */
    private function withoutTrace(string $text): string
    {
        $lines = explode("\n", $text);

        if (count($lines) > 1 && str_contains($lines[0], '::')) {
            array_shift($lines);
        }

        while (count($lines) > 1 && (trim((string) end($lines)) === '' || preg_match('~^\s*(at )?/?[\w.@/-]+\.[a-z]{2,4}:\d+$~', (string) end($lines)) === 1)) {
            array_pop($lines);
        }

        return str_replace($this->workspace.'/', '', implode("\n", $lines));
    }

    private static function unescape(string $text): string
    {
        return strtr($text, ['%0D' => '', '%0A' => "\n", '%3A' => ':', '%2C' => ',', '%25' => '%']);
    }
}
