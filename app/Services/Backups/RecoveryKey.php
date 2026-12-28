<?php

namespace App\Services\Backups;

use SensitiveParameter;

/**
 * The key every backup is locked with: 160 random bits, written so that
 * people can copy them. As it is written, it is the password of the zips.
 */
final class RecoveryKey
{
    /** Without 0, 1, I and O, which look like something else. */
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    private function __construct(#[SensitiveParameter] public readonly string $text) {}

    public static function generate(): self
    {
        $text = '';

        for ($n = 0; $n < 32; $n++) {
            $text .= ($n > 0 && $n % 4 === 0 ? '-' : '').self::ALPHABET[random_int(0, 31)];
        }

        return new self($text);
    }

    /** As somebody types it: spaces, small letters and missing dashes are forgiven. */
    public static function parse(#[SensitiveParameter] string $text): self
    {
        $letters = (string) preg_replace('/[\s-]+/', '', strtoupper($text));

        if (preg_match('/^['.self::ALPHABET.']{32}$/', $letters) !== 1) {
            throw new BackupException('That is not a recovery key: it has 32 letters and digits, in groups of four.');
        }

        return new self(implode('-', str_split($letters, 4)));
    }

    /** Tells one key from another without telling the key. */
    public function id(): string
    {
        return substr(hash('sha256', 'hub-backup-key:'.$this->text), 0, 12);
    }

    public function sign(string $text): string
    {
        return hash_hmac('sha256', $text, hash('sha256', 'hub-backup-manifest:'.$this->text, true));
    }
}
