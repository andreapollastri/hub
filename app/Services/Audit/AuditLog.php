<?php

namespace App\Services\Audit;

use App\Enums\AuditAction;
use App\Models\AuditEvent;
use App\Models\DeployToken;
use App\Models\PipelineRun;
use App\Models\Project;
use App\Models\Repository;
use App\Models\User;
use App\Services\Git\GitRepository;
use Illuminate\Support\Lottery;
use Illuminate\Support\Str;

/**
 * The security log: who did what, when, from where and through which door.
 *
 * It never holds a secret: a token, a key or a webhook is there with its
 * name, a push with its branches and commits.
 */
final class AuditLog
{
    /** Refs of one push that are written down; the count is always there. */
    private const MAX_REFS = 20;

    /** The address of whoever came in over SSH: there is no request to ask. */
    private ?string $sshClient = null;

    public function overSsh(string $ip): void
    {
        $this->sshClient = filter_var($ip, FILTER_VALIDATE_IP) ?: '';
    }

    /**
     * @param  array<string, mixed>  $details
     * @param  User|null  $person  whose account it is about
     */
    public function record(AuditAction $action, ?User $user = null, Project|Repository|null $on = null, ?string $subject = null, array $details = [], ?string $actor = null, ?User $person = null): void
    {
        [$door, $ip, $agent] = $this->from();

        // A log that cannot be written must not lock everybody out: the error is reported instead.
        rescue(fn () => AuditEvent::create([
            'action' => $action,
            'user_id' => $user?->id,
            'actor' => $user?->name ?? $actor ?? ($door === 'server' ? 'Server' : null),
            'project_id' => $on instanceof Repository ? $on->project_id : $on?->id,
            'repository_id' => $on instanceof Repository ? $on->id : null,
            'about' => $on === null ? null : Str::limit($on instanceof Repository ? $on->fullName() : $on->slug, 250, ''),
            // Somebody else's account: they find the line among their own
            'person_id' => $person === null || $person->is($user) ? null : $person->id,
            'subject' => $subject === null ? null : Str::limit($subject, 250, ''),
            'details' => $details === [] ? null : $details,
            'door' => $door,
            'ip' => $ip,
            'agent' => $agent === null ? null : Str::limit(mb_scrub($agent, 'UTF-8'), 250, ''),
        ]));

        Lottery::odds(1, 200)->winner(fn () => $this->forget())->choose();
    }

    /**
     * What a push moved. A branch that lost commits is told apart, because
     * that is the push nobody can undo by reading the history.
     *
     * @param  array<string, string>  $before  the refs before the push, from GitRepository::refs()
     * @param  array<string, string>  $after  the refs after it
     */
    public function pushed(Repository $repository, ?User $user, array $before, array $after): void
    {
        $git = $repository->git();
        $moved = [];

        foreach (array_unique([...array_keys($after), ...array_keys($before)]) as $ref) {
            [$from, $to] = [$before[$ref] ?? null, $after[$ref] ?? null];

            if ($from !== $to) {
                $moved[] = ['ref' => Str::after($ref, 'refs/heads/'), 'before' => $from, 'after' => $to, 'forced' => $from !== null && ($to === null || ! $git->contains($to, $from))];
            }
        }

        foreach ([[AuditAction::Pushed, false], [AuditAction::ForcePushed, true]] as [$action, $forced]) {
            $refs = array_values(array_filter($moved, fn (array $ref) => $ref['forced'] === $forced));

            if ($refs !== []) {
                $names = implode(', ', array_column(array_slice($refs, 0, 3), 'ref')).(count($refs) > 3 ? ' and '.(count($refs) - 3).' more' : '');
                $this->record($action, $user, $repository, $names, ['count' => count($refs), 'refs' => array_map(fn (array $ref) => array_diff_key($ref, ['forced' => 0]), array_slice($refs, 0, self::MAX_REFS))]);
            }
        }
    }

    /**
     * A clone or a fetch. Editors fetch every few minutes, so a person has one
     * line an hour for each repository and each door. A server that reads with
     * a deploy token is no person: its lines have the name of the token, and
     * the ones of a pipeline have its number.
     */
    public function fetched(Repository $repository, User|DeployToken|PipelineRun $reader): void
    {
        [$user, $actor] = match (true) {
            $reader instanceof User => [$reader, $reader->name],
            $reader instanceof PipelineRun => [null, Str::limit($reader->label(), 250, '')],
            default => [null, Str::limit('Deploy token '.$reader->name, 250, '')],
        };
        [$door] = $this->from();

        $known = AuditEvent::where('user_id', $user?->id)->where('actor', $actor)->where('repository_id', $repository->id)->where('door', $door)
            ->where('action', AuditAction::Fetched)->where('created_at', '>', now()->subHour())->exists();

        if (! $known) {
            $this->record(AuditAction::Fetched, $user, $repository, actor: $actor);
        }
    }

    /** Delete what is older than the log is meant to be. */
    public function forget(): int
    {
        $days = (int) config('hub.audit.days');

        return $days > 0 ? AuditEvent::where('created_at', '<', now()->subDays($days))->delete() : 0;
    }

    /**
     * @return array{0: string, 1: string|null, 2: string|null} the door, the address and the program
     */
    private function from(): array
    {
        if ($this->sshClient !== null) {
            return ['ssh', $this->sshClient ?: null, null];
        }

        $request = request();

        if ($request->route() === null) {
            return ['server', null, null];
        }

        $door = match (true) {
            $request->is('git/*') => 'https',
            $request->is('api/*') => 'api',
            $request->is('npm/*', 'composer/*') => 'registry',
            default => 'browser',
        };

        return [$door, $request->ip(), $request->userAgent()];
    }
}
