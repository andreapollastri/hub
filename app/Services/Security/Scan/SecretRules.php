<?php

namespace App\Services\Security\Scan;

/**
 * Keys and passwords that were written in a file.
 *
 * Every pattern here belongs to a service that gives its keys a shape of
 * their own, so a match is hardly ever something else: a push is refused for
 * them. What only looks like a password is in CodeRules, which refuses nothing.
 *
 * The hook that Git runs inside a push loads this file by itself, without
 * the framework: it uses nothing outside of PHP.
 */
final class SecretRules
{
    /** On the line, in any kind of comment: whoever wrote it knows what it is. */
    public const IGNORE = 'hub:ignore';

    /** Longer lines are data and not code: they are read this far. */
    private const LINE = 5000;

    /** @var array<string, array{0: string, 1: string}> what it is, and its shape */
    private const RULES = [
        // With the key after it, or on the next lines: the words alone are in every program that reads one
        'private-key' => ['A private key', '-----BEGIN (?:RSA |EC |DSA |OPENSSH |ENCRYPTED |PGP )?PRIVATE KEY(?: BLOCK)?-----(?:\s*$|(?:\\\\[nr]|\s)+[A-Za-z0-9+/]{40,}={0,2})'],
        'aws' => ['An access key of AWS', '\b(?:AKIA|ASIA)[0-9A-Z]{16}\b'],
        'github' => ['A token of GitHub', '\b(?:gh[pousr]_[A-Za-z0-9]{36,}|github_pat_[A-Za-z0-9_]{60,})\b'],
        'gitlab' => ['A token of GitLab', '\bgl(?:pat|cbt|dt|rt|ptt)-[A-Za-z0-9_-]{20,}'],
        'hub' => ['A token of Hub', '\bhub_(?:pat|dep)_[A-Za-z0-9]{30,}\b'],
        'stripe' => ['A secret key of Stripe', '\b(?:sk|rk)_live_[0-9a-zA-Z]{20,}'],
        'stripe-webhook' => ['A webhook secret of Stripe', '\bwhsec_[A-Za-z0-9+/]{32,}'],
        'slack' => ['A token of Slack', '\bxox[abeoprs]-[0-9A-Za-z-]{20,}'],
        'slack-webhook' => ['A webhook of Slack', 'https://hooks\.slack\.com/(?:services|workflows)/T[A-Za-z0-9_]{6,}/[A-Za-z0-9_/]{20,}'],
        'discord-webhook' => ['A webhook of Discord', 'https://(?:\w+\.)?discord(?:app)?\.com/api/webhooks/\d{15,}/[A-Za-z0-9_-]{50,}'],
        'google' => ['An API key of Google', '\bAIza[0-9A-Za-z_-]{35}\b'],
        'google-oauth' => ['A client secret of Google', '\bGOCSPX-[A-Za-z0-9_-]{20,}'],
        'openai' => ['A key of OpenAI', '\bsk-(?:proj-|svcacct-|admin-)?[A-Za-z0-9_-]{20,}T3BlbkFJ[A-Za-z0-9_-]{20,}'],
        'anthropic' => ['A key of Anthropic', '\bsk-ant-[a-z0-9]+-[A-Za-z0-9_-]{40,}'],
        'sendgrid' => ['A key of SendGrid', '\bSG\.[A-Za-z0-9_-]{20,}\.[A-Za-z0-9_-]{40,}'],
        'mailgun' => ['A key of Mailgun', '\bkey-[0-9a-f]{32}\b'],
        'mailchimp' => ['A key of Mailchimp', '\b[0-9a-f]{32}-us\d{1,2}\b'],
        'npm' => ['A token of npm', '\bnpm_[A-Za-z0-9]{36}\b'],
        'pypi' => ['A token of PyPI', '\bpypi-AgE[A-Za-z0-9_-]{50,}'],
        'digitalocean' => ['A token of DigitalOcean', '\bdo[opr]_v1_[a-f0-9]{64}\b'],
        'shopify' => ['A token of Shopify', '\bshp(?:at|ss|ca|pa)_[a-fA-F0-9]{32}\b'],
        'telegram' => ['The token of a Telegram bot', '\b\d{8,10}:AA[A-Za-z0-9_-]{33}\b'],
        'azure-storage' => ['An account key of Azure', '\bAccountKey=[A-Za-z0-9+/]{80,}={0,2}'],
        'laravel-key' => ['The key of a Laravel application', '\bAPP_KEY\s*=\s*["\']?base64:[A-Za-z0-9+/]{43}='],
    ];

    /** Where the key of an application opens nothing: it is for the tests, or an example. */
    private const HARMLESS = '~(?:^|/)(?:tests?|\.github)/|\.env\.(?!prod|staging|live|local)|(?:^|/)phpunit~i';

    /**
     * What a line holds, or nothing.
     *
     * @return list<array{rule: string, title: string, found: string}>
     */
    public static function in(string $line, string $path = ''): array
    {
        $line = substr($line, 0, self::LINE);

        if (stripos($line, self::IGNORE) !== false) {
            return [];
        }

        $found = [];

        foreach (self::RULES as $rule => [$title, $pattern]) {
            if (preg_match('~'.$pattern.'~', $line, $m) === 1 && ! self::isPretend($m[0]) && ($rule !== 'laravel-key' || preg_match(self::HARMLESS, $path) !== 1)) {
                $found[] = ['rule' => $rule, 'title' => $title, 'found' => $m[0]];
            }
        }

        return $found;
    }

    /** Enough to recognise a key, and not to use it: "sk_live_51••••••". */
    public static function mask(string $secret): string
    {
        return str_starts_with($secret, '-----') ? substr($secret, 0, strpos($secret, '-----', 5) + 5) : substr($secret, 0, min(12, intdiv(strlen($secret), 3))).'••••••';
    }

    /** What is written in the documentation of a service, or typed to fill a space. */
    private static function isPretend(string $secret): bool
    {
        if (str_starts_with($secret, '-----')) {
            return false;
        }

        // "AKIAIOSFODNN7EXAMPLE", "sk_live_xxxxxxxx", "ghp_000000000", "key-1234567890..."
        return preg_match('~example|dummy|placeholder|changeme|your[_-]|xxxxx|\.\.\.|0123456789|1234567890|abcdefgh|(.)\1{7,}~i', $secret) === 1;
    }
}
