<?php

namespace App\Services\Git;

use App\Enums\ProjectRole;
use App\Models\Repository;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Changes one file and commits it, for the web editor and the API.
 */
final class FileEditor
{
    public function __construct(private readonly PushRecorder $pushes, private readonly PushedSecrets $allowed) {}

    /**
     * Put this content in a file, on top of the commit it was read from. For
     * a branch that exists Git refuses when somebody pushed in the meantime.
     *
     * @param  string|null  $base  the commit the change starts from, null for the first one of all
     * @param  bool  $new  the branch is made for this change
     * @param  string|null  $was  what the file holds there, null for a new one
     * @param  bool  $allowSecrets  the person has seen that there is a secret in it
     */
    public function commit(Repository $repository, ProjectRole $role, User $by, string $branch, ?string $base, bool $new, string $path, ?string $was, string $content, string $message, bool $allowSecrets = false): string
    {
        $git = $repository->git();

        if ($new && ! GitRepository::isValidBranchName($branch)) {
            throw ValidationException::withMessages(['branch' => 'This is not a valid branch name.']);
        }

        if ($refusal = BranchRules::refusal($repository, $role, $branch)) {
            throw ValidationException::withMessages([$new ? 'branch' : 'content' => $refusal]);
        }

        $secrets = $repository->refuse_secrets ? PushedSecrets::added((string) $was, $content, $path) : [];

        if ($secrets !== [] && ! $allowSecrets) {
            throw ValidationException::withMessages(['secrets' => $secrets[0]['title'].' on line '.$secrets[0]['line'].'. Once it is in the history, everybody who reads the code has it.']);
        }

        $before = $git->refs();

        try {
            $commit = $git->commitFile($branch, $base, $path, $content, $message, $by->name, $by->email, $new);
        } catch (GitException $e) {
            throw ValidationException::withMessages([$new && str_contains($e->getMessage(), 'branch') ? 'branch' : 'content' => $e->getMessage()]);
        }

        $this->allowed->record($repository, $by, $secrets);
        // A commit from the editor is a push like any other
        $this->pushes->record($repository, $by, $before, 'editor');

        return $commit;
    }
}
