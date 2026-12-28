<?php

namespace App\Services\Git;

use App\Enums\AuditAction;
use App\Models\Repository;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Security\Scan\SecretRules;
use Symfony\Component\Process\PhpExecutableFinder;

/**
 * Secrets in what somebody sends. A push is refused by Git itself, in
 * resources/git-hooks/pre-receive; the web editor asks here.
 */
final class PushedSecrets
{
    public function __construct(private readonly AuditLog $audit) {}

    /** @return array<string, string> what the hook needs in its environment */
    public static function environment(Repository $repository, ?User $by): array
    {
        return $repository->refuse_secrets
            ? ['HUB_SECRETS' => 'refuse', 'HUB_USER' => (string) ($by->id ?? 0), 'HUB_PHP' => (new PhpExecutableFinder)->find(false) ?: 'php']
            : ['HUB_SECRETS' => ''];
    }

    /**
     * The secrets a new version of a file has and the old one had not.
     *
     * @return list<array{title: string, path: string, line: int}>
     */
    public static function added(string $before, string $after, string $path): array
    {
        $old = array_flip(explode("\n", $before));
        $found = [];

        foreach (explode("\n", $after) as $i => $line) {
            foreach (isset($old[$line]) ? [] : SecretRules::in($line, $path) as $secret) {
                $found[] = ['title' => $secret['title'], 'path' => $path, 'line' => $i + 1];
            }
        }

        return $found;
    }

    /** Write down who said that a secret can go in, if somebody just did. */
    public function record(Repository $repository, User $by, array $allowed = []): void
    {
        $note = $repository->storagePath().'/hub-secrets-'.$by->id;

        if (is_file($note)) {
            $allowed = [...$allowed, ...(json_decode((string) file_get_contents($note), true) ?: [])];
            @unlink($note);
        }

        foreach (array_slice($allowed, 0, 20) as $secret) {
            $this->audit->record(AuditAction::SecretAllowed, $by, $repository, $secret['title'].' · '.$secret['path'].':'.$secret['line']);
        }
    }
}
