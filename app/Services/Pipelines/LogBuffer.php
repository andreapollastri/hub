<?php

namespace App\Services\Pipelines;

/**
 * The log of one step while it is being written.
 *
 * Output arrives in pieces that may end in the middle of a line, so a line
 * is cleaned only when it is whole: the values of the secrets are replaced,
 * colour codes are dropped, and the redrawn lines of a progress bar become
 * one. The log stops growing at its limit and says so.
 */
final class LogBuffer
{
    public const MASK = '••••••';

    private string $log = '';

    private string $pending = '';

    private bool $truncated = false;

    private bool $dirty = false;

    /** @var list<string> */
    private array $secrets;

    /**
     * @param  list<string>  $secrets  values that must never appear
     */
    public function __construct(array $secrets, private readonly int $maxBytes)
    {
        // A secret of several lines (a private key) is also hidden line by line: its lines may arrive one at a time.
        foreach ($secrets as $value) {
            if (str_contains($value, "\n")) {
                array_push($secrets, ...array_filter(array_map('trim', explode("\n", $value)), fn (string $line) => strlen($line) >= 8));
            }
        }

        // Longest first, so that a secret that contains another is replaced whole.
        $secrets = array_values(array_unique(array_filter($secrets, fn (string $value) => strlen($value) >= 4)));
        usort($secrets, fn (string $a, string $b) => strlen($b) <=> strlen($a));

        $this->secrets = $secrets;
    }

    public function write(string $chunk): void
    {
        $this->pending .= $chunk;
        $end = strrpos($this->pending, "\n");

        // Only whole lines are cleaned and kept: the rest waits for its end, unless it is a very long line.
        if ($end === false) {
            if (strlen($this->pending) > 16384) {
                $this->append($this->pending);
                $this->pending = '';
            }

            return;
        }

        $this->append(substr($this->pending, 0, $end + 1));
        $this->pending = substr($this->pending, $end + 1);
    }

    /**
     * A line of Hub's own, about what is happening to the step.
     */
    public function note(string $line): void
    {
        $this->flush();
        $this->append(rtrim($line)."\n");
    }

    /**
     * Write out what is left when the step ends.
     */
    public function flush(): void
    {
        if ($this->pending !== '') {
            $this->append($this->pending.(str_ends_with($this->pending, "\n") ? '' : "\n"));
            $this->pending = '';
        }
    }

    /** The same cleaning for a text that does not go in the log. */
    public function hide(string $text): string
    {
        return $this->clean($text);
    }

    public function text(): string
    {
        return $this->log;
    }

    /**
     * True once since the last time it was asked, when there is something new to save.
     */
    public function changed(): bool
    {
        [$dirty, $this->dirty] = [$this->dirty, false];

        return $dirty;
    }

    private function append(string $text): void
    {
        if ($this->truncated) {
            return;
        }

        $text = $this->clean($text);

        if (strlen($this->log) + strlen($text) > $this->maxBytes) {
            $text = mb_strcut($text, 0, max(0, $this->maxBytes - strlen($this->log)));
            $text .= (str_ends_with($text, "\n") || $text === '' ? '' : "\n").'[The log stops here: it reached '.round($this->maxBytes / 1024).' KB.]'."\n";
            $this->truncated = true;
        }

        $this->log .= $text;
        $this->dirty = true;
    }

    private function clean(string $text): string
    {
        if ($this->secrets !== []) {
            $text = str_replace($this->secrets, self::MASK, $text);
        }

        // Colours and cursor movements, then the lines a progress bar drew over itself.
        $text = (string) preg_replace('/\x1B(?:\[[0-?]*[ -\/]*[@-~]|\][^\x07\x1B]*(?:\x07|\x1B\\\\)|[@-Z\\\\-_])/', '', $text);
        $text = str_replace("\r\n", "\n", $text);
        $text = (string) preg_replace('/^[^\n]*\r(?=[^\n])/m', '', $text);
        $text = str_replace("\r", '', $text);

        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        }

        return $text;
    }
}
