<?php

namespace App\Services\Packages\Npm;

use Generator;
use RuntimeException;

/**
 * Walks a JSON object in a file without loading it. The document of one npm
 * package can be tens of megabytes: read whole, a few of them would use up
 * the memory of a request. Read this way, only one member is in memory.
 *
 * Members of the root are returned as [key, null, raw JSON]. For the keys in
 * $open the members of that object are returned instead, as [key, key in
 * it, raw JSON], and the keys in $skip are passed over without being kept.
 */
final class JsonMembers
{
    private const CHUNK = 262144;

    /** @var resource */
    private $handle;

    private string $buffer = '';

    private int $at = 0;

    /**
     * @param  list<string>  $open
     * @param  list<string>|null  $only  When given, every other key of the root is passed over
     * @return Generator<int, array{0: string, 1: ?string, 2: string}>
     */
    public static function of(string $path, array $open = [], ?array $only = null): Generator
    {
        $reader = new self;
        $reader->handle = fopen($path, 'rb') ?: throw new RuntimeException('The document cannot be opened.');

        try {
            yield from $reader->object(function (string $key) use ($reader, $open, $only) {
                if ($only !== null && ! in_array($key, $only, true)) {
                    $reader->value(false);

                    return;
                }

                if (in_array($key, $open, true) && $reader->peek() === '{') {
                    foreach ($reader->object(fn (string $inner) => yield [$key, $inner, $reader->value(true)]) as $member) {
                        yield $member;
                    }

                    return;
                }

                yield [$key, null, $reader->value(true)];
            });
        } finally {
            fclose($reader->handle);
        }
    }

    /**
     * @param  callable(string): iterable<mixed>|callable(string): void  $member
     */
    private function object(callable $member): Generator
    {
        if ($this->peek() !== '{') {
            throw new RuntimeException('The document is not a JSON object.');
        }

        $this->at++;

        while (true) {
            $next = $this->peek();

            if ($next === '}') {
                $this->at++;

                return;
            }

            if ($next === ',') {
                $this->at++;

                continue;
            }

            $key = json_decode($this->value(true));

            if (! is_string($key) || $this->peek() !== ':') {
                throw new RuntimeException('The document is not valid JSON.');
            }

            $this->at++;
            $produced = $member($key);

            if ($produced instanceof Generator) {
                yield from $produced;
            }
        }
    }

    /**
     * The next character that is not white space, without moving past it.
     */
    private function peek(): string
    {
        while (true) {
            $this->at += strspn($this->buffer, " \t\r\n", $this->at);

            if ($this->at < strlen($this->buffer)) {
                return $this->buffer[$this->at];
            }

            if (! $this->more()) {
                throw new RuntimeException('The document ends too early.');
            }
        }
    }

    /**
     * Move past the next value. Returns its text when asked to keep it.
     */
    private function value(bool $keep): string
    {
        $first = $this->peek();
        $start = $this->at;
        $kept = '';

        // What is behind the cursor is dropped as the cursor moves, so that a
        // value larger than the buffer never has to be in memory at once.
        $flush = function () use (&$start, &$kept, $keep) {
            if ($keep) {
                $kept .= substr($this->buffer, $start, $this->at - $start);
            }

            $this->buffer = substr($this->buffer, $this->at);
            $this->at = $start = 0;
        };

        if ($first === '"') {
            $this->at++;
            $this->string($flush);
        } elseif ($first === '{' || $first === '[') {
            $depth = 0;

            do {
                $this->at += strcspn($this->buffer, '"{}[]', $this->at);

                if ($this->at >= strlen($this->buffer)) {
                    $flush();

                    if (! $this->more()) {
                        throw new RuntimeException('The document ends too early.');
                    }

                    continue;
                }

                $char = $this->buffer[$this->at++];

                if ($char === '"') {
                    $this->string($flush);
                } else {
                    $depth += $char === '{' || $char === '[' ? 1 : -1;
                }
            } while ($depth > 0);
        } else {
            while (true) {
                $this->at += strcspn($this->buffer, ",}] \t\r\n", $this->at);

                if ($this->at < strlen($this->buffer) || ! $this->more()) {
                    break;
                }
            }
        }

        $text = $keep ? $kept.substr($this->buffer, $start, $this->at - $start) : '';

        if ($this->at > self::CHUNK) {
            $this->buffer = substr($this->buffer, $this->at);
            $this->at = 0;
        }

        return $text;
    }

    /**
     * Move past the rest of a string whose opening quote was just read.
     */
    private function string(callable $flush): void
    {
        while (true) {
            $this->at += strcspn($this->buffer, '"\\', $this->at);

            if ($this->at >= strlen($this->buffer)) {
                $flush();

                if (! $this->more()) {
                    throw new RuntimeException('The document ends too early.');
                }

                continue;
            }

            if ($this->buffer[$this->at] === '"') {
                $this->at++;

                return;
            }

            // A backslash and the character it escapes, which may be in the next chunk.
            if ($this->at + 1 >= strlen($this->buffer) && ! $this->more()) {
                throw new RuntimeException('The document ends too early.');
            }

            $this->at += 2;
        }
    }

    private function more(): bool
    {
        $chunk = fread($this->handle, self::CHUNK);

        if ($chunk === false || $chunk === '') {
            return false;
        }

        $this->buffer .= $chunk;

        return true;
    }
}
