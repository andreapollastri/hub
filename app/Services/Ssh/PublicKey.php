<?php

namespace App\Services\Ssh;

use InvalidArgumentException;

/**
 * An SSH public key, read from the line of a .pub file:
 *
 *     ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAI… sara@laptop
 *
 * What a person pastes ends in the answer sshd gets from Hub, so nothing but
 * a known type and clean base64 may come out of here.
 */
final class PublicKey
{
    /** The types sshd and Git clients agree on today. DSA and the like are gone from OpenSSH. */
    private const TYPES = [
        'ssh-ed25519',
        'sk-ssh-ed25519@openssh.com',
        'ecdsa-sha2-nistp256',
        'ecdsa-sha2-nistp384',
        'ecdsa-sha2-nistp521',
        'sk-ecdsa-sha2-nistp256@openssh.com',
        'ssh-rsa',
    ];

    private const MIN_RSA_BITS = 2048;

    private function __construct(
        public readonly string $type,
        public readonly string $data,
        public readonly string $comment,
    ) {}

    /**
     * @throws InvalidArgumentException with the reason, in words for the person who pasted it
     */
    public static function parse(string $text): self
    {
        $text = trim($text);

        if (str_contains($text, 'PRIVATE KEY')) {
            throw new InvalidArgumentException('This is a private key: it must never leave your computer. Paste the public one, from the file that ends in .pub.');
        }

        $parts = preg_split('/\s+/', $text, 3) ?: [];

        if (count($parts) < 2 || preg_match('/[\r\n]/', $text) === 1) {
            throw new InvalidArgumentException('Paste one whole line of a .pub file. It starts with a type, such as ssh-ed25519.');
        }

        [$type, $data] = $parts;

        if (! in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException('Hub takes Ed25519, ECDSA and RSA keys, and the line starts with something else. Paste the content of the .pub file as it is.');
        }

        $blob = base64_decode($data, true);

        if ($blob === false || base64_encode($blob) !== $data) {
            throw new InvalidArgumentException('The key is damaged: copy the whole line of the .pub file again.');
        }

        $fields = self::fields($blob);

        // The type is written twice, in the line and in the key itself.
        if (count($fields) < 2 || $fields[0] !== $type) {
            throw new InvalidArgumentException('The key is damaged: copy the whole line of the .pub file again.');
        }

        if ($type === 'ssh-rsa' && strlen(ltrim($fields[2] ?? '', "\0")) * 8 < self::MIN_RSA_BITS) {
            throw new InvalidArgumentException('This RSA key is shorter than '.self::MIN_RSA_BITS.' bits. Create a new one: ssh-keygen -t ed25519');
        }

        return new self($type, $data, trim($parts[2] ?? ''));
    }

    /** What sshd and ssh-keygen print for this key: SHA256:… */
    public function fingerprint(): string
    {
        return self::fingerprintOf($this->data);
    }

    public static function fingerprintOf(string $data): string
    {
        return 'SHA256:'.rtrim(base64_encode(hash('sha256', (string) base64_decode($data, true), true)), '=');
    }

    /**
     * The strings a key is made of: each one after its length, in four bytes.
     *
     * @return list<string>
     */
    private static function fields(string $blob): array
    {
        $fields = [];

        for ($at = 0; $at < strlen($blob); $at += 4 + $length) {
            $length = unpack('N', substr($blob, $at, 4).'    ')[1];

            if ($at + 4 + $length > strlen($blob)) {
                return [];
            }

            $fields[] = substr($blob, $at + 4, $length);
        }

        return $fields;
    }
}
