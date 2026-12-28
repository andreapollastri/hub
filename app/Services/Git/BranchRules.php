<?php

namespace App\Services\Git;

use App\Enums\AuditAction;
use App\Enums\ProjectRole;
use App\Models\BranchRule;
use App\Models\Environment;
use App\Models\Repository;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Deployments\Environments;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Protected branches. A push goes through Git, so Git is asked to refuse it:
 * resources/git-hooks/update runs inside it, with the rules this class writes
 * for the person who pushes. The web editor and the pull requests ask here.
 */
final class BranchRules
{
    public const LIMIT = 30;

    public function __construct(private readonly AuditLog $audit) {}

    /**
     * The rules of a branch, with the strictest answer of each.
     *
     * @return Collection<int, BranchRule>
     */
    public static function of(Repository $repository, string $branch): Collection
    {
        $ours = str_starts_with($branch, Environment::BRANCHES) ? Environments::guard($repository) : null;

        return $repository->branchRules->concat(array_filter([$ours]))->filter(fn (BranchRule $rule) => $rule->covers($branch))->values();
    }

    /** Why this role cannot push to a branch, or null when it can. */
    public static function refusal(Repository $repository, ProjectRole $role, string $branch): ?string
    {
        $rule = self::of($repository, $branch)->first(fn (BranchRule $rule) => ! $rule->letsPush($role));

        return $rule === null ? null : $branch.' is protected: '.$rule->whoPushes();
    }

    /**
     * What a Git process that receives a push needs in its environment.
     *
     * @return array<string, string>
     */
    public static function environment(Repository $repository, ProjectRole $role, ?User $by): array
    {
        // Where Hub keeps the commits of the pull requests: nobody sees or touches it from outside
        $config = ['transfer.hideRefs' => 'refs/hub', 'receive.advertisePushOptions' => 'true'];
        $rules = $repository->branchRules()->get()->concat(array_filter([Environments::guard($repository)]));
        $lines = [];

        if ($rules->isNotEmpty() || $repository->refuse_secrets) {
            $config['core.hooksPath'] = self::hooks();

            foreach ($rules as $rule) {
                $lines[] = implode("\t", [
                    $rule->pattern, (int) $rule->letsPush($role), (int) ($rule->letsPush($role) || ($rule->exists && $role->canManage())),
                    (int) $rule->force, (int) $rule->delete, $rule->whoPushes(),
                ]);
            }
        }

        return self::config($config) + ['HUB_BRANCH_RULES' => implode("\n", $lines)] + PushedSecrets::environment($repository, $by);
    }

    /**
     * Settings for one Git process, without touching the ones of the repository.
     *
     * @param  array<string, string>  $settings
     * @return array<string, string>
     */
    public static function config(array $settings): array
    {
        $environment = ['GIT_CONFIG_COUNT' => (string) count($settings)];

        foreach (array_keys($settings) as $i => $key) {
            $environment['GIT_CONFIG_KEY_'.$i] = $key;
            $environment['GIT_CONFIG_VALUE_'.$i] = $settings[$key];
        }

        return $environment;
    }

    /** Git passes over a hook it cannot run: better no push at all than one nobody looked at. */
    private static function hooks(): string
    {
        $directory = resource_path('git-hooks');

        foreach (['update', 'pre-receive'] as $hook) {
            if (! is_executable($directory.'/'.$hook) && ! @chmod($directory.'/'.$hook, 0755)) {
                throw new GitException('The file '.$directory.'/'.$hook.' cannot be run, so nothing can look at a push.');
            }
        }

        return $directory;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function save(Repository $repository, ?BranchRule $rule, array $input, User $by): BranchRule
    {
        $rule ??= $repository->branchRules()->make();
        $roles = ['owner', 'maintainer', 'developer'];

        $data = Validator::make($input, [
            'pattern' => ['required', 'string', 'max:200', 'regex:~^[A-Za-z0-9*][A-Za-z0-9._/*+-]*$~', Rule::unique('branch_rules')->where('repository_id', $repository->id)->ignore($rule->id)],
            'push' => ['required', Rule::in([BranchRule::NOBODY, ...$roles])],
            'merge' => ['required', Rule::in($roles)],
            'force' => ['boolean'],
            'delete' => ['boolean'],
            'approvals' => ['integer', 'min:0', 'max:5'],
            'pipeline' => ['boolean'],
            'security' => ['boolean'],
        ], [
            'pattern.regex' => 'Write the name of a branch, with * for anything: main, release/*.',
            'pattern.unique' => 'There is a rule for this already.',
        ])->validate();

        if (! $rule->exists && $repository->branchRules()->count() >= self::LIMIT) {
            throw ValidationException::withMessages(['pattern' => 'A repository has '.self::LIMIT.' rules at most.']);
        }

        $rule->fill($data);
        $new = ! $rule->exists;

        if ($rule->isDirty() || $new) {
            $rule->save();
            $this->audit->record($new ? AuditAction::BranchProtected : AuditAction::BranchRuleChanged, $by, $repository, $rule->pattern, $rule->only(['push', 'merge', 'force', 'delete', 'approvals', 'pipeline', 'security']));
        }

        return $rule;
    }

    public function remove(Repository $repository, BranchRule $rule, User $by): void
    {
        $rule->delete();
        $this->audit->record(AuditAction::BranchUnprotected, $by, $repository, $rule->pattern);
    }

    /**
     * A rule as the pages and the API show it.
     *
     * @return array<string, mixed>
     */
    public static function present(BranchRule $rule): array
    {
        return $rule->only(['id', 'pattern', 'push', 'merge', 'force', 'delete', 'approvals', 'pipeline', 'security']);
    }
}
