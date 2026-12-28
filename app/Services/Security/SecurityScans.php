<?php

namespace App\Services\Security;

use App\Enums\AuditAction;
use App\Enums\DismissReason;
use App\Enums\FindingState;
use App\Enums\PullRequestStatus;
use App\Events\FindingsOpened;
use App\Jobs\ScanCommit;
use App\Models\PullRequest;
use App\Models\Repository;
use App\Models\SecurityFinding;
use App\Models\SecurityScan;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Git\GitException;
use App\Services\Packages\Severity;
use App\Services\Security\Scan\CommitScanner;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * The scans of the repositories: which commits are looked at, and what
 * becomes of what is found.
 *
 * The default branch is what counts: its findings are opened, fixed and
 * dismissed. The other commits, the ones of a pull request or of a release,
 * are compared with that.
 */
final class SecurityScans
{
    /** From here on a finding stops what asks for a clean commit. */
    public const STOPS = 'high';

    /** Days the scan of a commit nobody waits for is kept. */
    private const KEEP = 30;

    public function __construct(private readonly CommitScanner $scanner, private readonly AuditLog $audit) {}

    /** Look at the default branch after it moved. */
    public function pushed(Repository $repository, array $before, array $after): void
    {
        $ref = 'refs/heads/'.$repository->default_branch;

        if (isset($after[$ref]) && ($before[$ref] ?? null) !== $after[$ref]) {
            $this->ask($repository, $after[$ref]);
        }
    }

    /** What a pull request brings is the difference between two scans. */
    public function forPull(PullRequest $pull): void
    {
        if ($pull->isOpen()) {
            $this->ask($pull->repository, $pull->base_sha);
            $this->ask($pull->repository, $pull->head_sha);
        }
    }

    /** A scan of this commit, or the place of one that the worker is about to fill. */
    public function ask(Repository $repository, string $commit, bool $again = false): SecurityScan
    {
        $scan = SecurityScan::firstOrCreate(['repository_id' => $repository->id, 'commit_sha' => $commit], ['created_at' => now()]);

        if ($scan->wasRecentlyCreated || ($again && $scan->finished_at !== null)) {
            ScanCommit::dispatch($repository->id, $commit)->afterCommit();
        }

        return $scan;
    }

    public function of(Repository $repository, string $commit): ?SecurityScan
    {
        return SecurityScan::where('repository_id', $repository->id)->where('commit_sha', $commit)->first();
    }

    /** Look at the last commit of the default branch again: the advisories change while the code does not. */
    public function again(Repository $repository): bool
    {
        $commit = $repository->git()->branchCommit($repository->default_branch);

        if ($commit === null) {
            return false;
        }

        $this->ask($repository, $commit, again: true);

        return true;
    }

    /** Done by the worker. */
    public function run(Repository $repository, string $commit): SecurityScan
    {
        $scan = SecurityScan::firstOrNew(['repository_id' => $repository->id, 'commit_sha' => $commit], ['created_at' => now()]);

        try {
            $scan->fill($this->scanner->scan($repository->git(), $commit) + ['error' => null]);
        } catch (GitException $e) {
            $scan->error = Str::limit($e->getMessage(), 400);
        }

        $scan->finished_at = now();
        $scan->save();

        if ($scan->isGood() && $repository->git()->branchCommit($repository->default_branch) === $commit) {
            $this->keep($repository, $scan);
        }

        return $scan;
    }

    /** The findings of the default branch become what this scan says. */
    private function keep(Repository $repository, SecurityScan $scan): void
    {
        $first = ! SecurityFinding::where('repository_id', $repository->id)->whereNotNull('seen_at')->exists();
        $opened = DB::transaction(function () use ($repository, $scan) {
            $known = SecurityFinding::where('repository_id', $repository->id)->get()->keyBy('fingerprint');
            $opened = [];

            foreach ($scan->findings as $found) {
                $finding = $known->pull($found['fingerprint']) ?? new SecurityFinding(['repository_id' => $repository->id, 'fingerprint' => $found['fingerprint'], 'state' => FindingState::Open]);
                $new = ! $finding->exists || $finding->state === FindingState::Fixed;
                $finding->fill($found + ['gone_at' => null, 'fixed_at' => null]);
                $finding->seen_at ??= now();

                if ($new) {
                    $finding->state = FindingState::Open;
                    $opened[] = $finding;
                }

                $finding->save();
            }

            foreach ($known->whereNotNull('seen_at')->whereNull('gone_at') as $finding) {
                if ($finding->kind->value === 'dependency' && CommitScanner::skippedDependencies($scan->remark)) {
                    continue;
                }

                if ($finding->kind->value === 'secret' && $finding->state === FindingState::Open) {
                    // Taking a key out of a file does not take it out of the history: it stays open until it is revoked
                    $finding->update(['gone_at' => now()]);
                } elseif ($finding->state === FindingState::Open) {
                    $finding->update(['state' => FindingState::Fixed, 'fixed_at' => now()]);
                }
            }

            return $opened;
        });

        $bad = array_values(array_filter($opened, fn (SecurityFinding $finding) => Severity::reaches($finding->severity, self::STOPS)));

        if ($bad !== []) {
            rescue(fn () => FindingsOpened::dispatch($repository, $bad, $first));
        }
    }

    /**
     * What a commit has that nobody dismissed, worst first. Null while the
     * scan is not over; a scan that failed counts as one that is not.
     *
     * @param  string|null  $since  leave out what this commit had already
     * @return list<array<string, mixed>>|null
     */
    public function open(Repository $repository, string $commit, ?string $since = null): ?array
    {
        $scan = $this->of($repository, $commit);
        $older = $since === null ? null : $this->of($repository, $since);

        if ($scan?->isGood() !== true || ($since !== null && $older?->isGood() !== true)) {
            return null;
        }

        $skip = collect($older?->findings)->pluck('fingerprint')
            ->merge(SecurityFinding::where('repository_id', $repository->id)->where('state', FindingState::Dismissed)->pluck('fingerprint'))->flip();

        return array_values(array_filter($scan->findings ?? [], fn (array $finding) => ! $skip->has($finding['fingerprint'])));
    }

    /**
     * The ones that stop a merge or a release.
     *
     * @param  list<array<string, mixed>>  $findings
     * @return list<array<string, mixed>>
     */
    public static function stopping(array $findings): array
    {
        return array_values(array_filter($findings, fn (array $finding) => Severity::reaches($finding['severity'], self::STOPS)));
    }

    /** Whether a push that brings a new secret is sent back. */
    public function refuseSecrets(Repository $repository, bool $refuse, User $by): void
    {
        $repository->refuse_secrets = $refuse;

        if ($repository->isDirty('refuse_secrets')) {
            $repository->save();
            $this->audit->record(AuditAction::SecretsRuleChanged, $by, $repository, $refuse ? 'Pushes with a secret are refused' : 'Pushes with a secret are taken');
        }
    }

    /**
     * Somebody looked at it: it does not count any more, here and in the pull
     * requests that have it.
     *
     * @param  array<string, mixed>  $input  reason, note
     */
    public function dismiss(Repository $repository, string $fingerprint, array $input, User $by): SecurityFinding
    {
        $data = Validator::make($input, ['reason' => ['required', Rule::enum(DismissReason::class)], 'note' => ['nullable', 'string', 'max:1000']], ['reason.required' => 'Choose a reason.'])->validate();
        $finding = $this->find($repository, $fingerprint);
        $finding->fill(['state' => FindingState::Dismissed, 'reason' => $data['reason'], 'note' => $data['note'] ?? null, 'decided_by' => $by->id, 'decided_at' => now()])->save();
        $this->audit->record(AuditAction::FindingDismissed, $by, $repository, self::name($finding), array_filter(['reason' => $data['reason'], 'note' => $data['note'] ?? null]));

        return $finding;
    }

    public function reopen(Repository $repository, string $fingerprint, User $by): SecurityFinding
    {
        $finding = $this->find($repository, $fingerprint);

        if ($finding->state === FindingState::Dismissed) {
            $finding->fill(['state' => FindingState::Open, 'reason' => null, 'note' => null, 'decided_by' => null, 'decided_at' => null]);
            // One that was only in a pull request is not of the default branch
            $finding->seen_at === null ? $finding->delete() : $finding->save();
            $this->audit->record(AuditAction::FindingReopened, $by, $repository, self::name($finding));
        }

        return $finding;
    }

    /** One of the default branch, or one that a pull request brings. */
    private function find(Repository $repository, string $fingerprint): SecurityFinding
    {
        $finding = SecurityFinding::where('repository_id', $repository->id)->where('fingerprint', $fingerprint)->first();

        if ($finding !== null) {
            return $finding;
        }

        $heads = $repository->pullRequests()->where('status', PullRequestStatus::Open)->pluck('head_sha');

        foreach (SecurityScan::where('repository_id', $repository->id)->whereIn('commit_sha', $heads)->get() as $scan) {
            foreach ($scan->findings ?? [] as $found) {
                if ($found['fingerprint'] === $fingerprint) {
                    return new SecurityFinding($found + ['repository_id' => $repository->id]);
                }
            }
        }

        abort(404);
    }

    private static function name(SecurityFinding $finding): string
    {
        return $finding->title.' · '.($finding->details['package'] ?? $finding->path.($finding->line === null ? '' : ':'.$finding->line));
    }

    /** Forget the scans of old commits: the findings of the default branch stay. */
    public function prune(): int
    {
        $wanted = PullRequest::where('status', PullRequestStatus::Open)->get(['head_sha', 'base_sha'])->flatMap(fn (PullRequest $pull) => [$pull->head_sha, $pull->base_sha])->unique();

        return SecurityScan::where('created_at', '<', now()->subDays(self::KEEP))->whereNotIn('id', SecurityScan::selectRaw('max(id)')->groupBy('repository_id'))->whereNotIn('commit_sha', $wanted)->delete();
    }

    /**
     * The findings of a list, the worst first. One that is only in a pull
     * request is not among them, until it comes in or somebody dismisses it.
     *
     * @param  Builder<SecurityFinding>  $query
     * @return Builder<SecurityFinding>
     */
    public static function listed(Builder $query): Builder
    {
        return $query->where(fn (Builder $either) => $either->whereNotNull('seen_at')->orWhere('state', FindingState::Dismissed))
            ->orderByRaw("case severity when 'critical' then 0 when 'high' then 1 when 'medium' then 2 else 3 end")->orderByDesc('seen_at')->orderBy('id');
    }

    /**
     * A finding as the pages and the API show it.
     *
     * @param  SecurityFinding|array<string, mixed>  $finding
     * @return array<string, mixed>
     */
    public static function present(SecurityFinding|array $finding): array
    {
        $one = is_array($finding) ? new SecurityFinding($finding) : $finding;

        return $one->only(['fingerprint', 'rule', 'severity', 'title', 'path', 'line', 'excerpt', 'details', 'note']) + [
            'kind' => $one->kind->value,
            'state' => ($one->state ?? FindingState::Open)->value,
            'reason' => $one->reason?->value,
            'reason_label' => $one->reason?->label(),
            'decided_by' => $one->exists ? $one->decidedBy?->name : null,
            'decided_at' => $one->decided_at?->getTimestamp(),
            'seen_at' => $one->seen_at?->getTimestamp(),
            'gone_at' => $one->gone_at?->getTimestamp(),
            'fixed_at' => $one->fixed_at?->getTimestamp(),
        ];
    }
}
