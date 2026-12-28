<?php

namespace App\Services\Mirrors;

use App\Enums\AuditAction;
use App\Events\MirrorStopped;
use App\Jobs\SyncMirror;
use App\Models\GitMirror;
use App\Models\Repository;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Deployments\Environments;
use App\Services\Webhooks\WebhookAddress;
use App\Services\Webhooks\WebhookException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Keeps a copy of a repository on GitHub, or on another Git host.
 *
 * It goes one way. What is here wins over what Hub itself put there, also when
 * the history of a branch was rewritten. What somebody else pushed there is
 * never thrown away: that branch stays behind, and a person decides.
 */
final class GitMirrors
{
    /** Refs in one call of Git: the list travels on a command line. */
    private const AT_ONCE = 200;

    private const TIMEOUT = 800;

    /** Failures in a row before people hear of it: a host that is down for ten minutes is no news. */
    private const NEWS = 3;

    public const DIVERGED = 'diverged';

    public const REFUSED = 'refused';

    public function __construct(private readonly Remotes $remotes, private readonly WebhookAddress $address, private readonly AuditLog $audit) {}

    /**
     * @param  array<string, mixed>  $input  url, token, branches (names, with * for anything), tags
     */
    public function save(Repository $repository, array $input, User $by): GitMirror
    {
        $mirror = $repository->mirror()->first() ?? $repository->mirror()->make();
        $new = ! $mirror->exists;

        if (is_string($input['branches'] ?? null)) {
            $input['branches'] = preg_split('/[\s,]+/', $input['branches'], -1, PREG_SPLIT_NO_EMPTY);
        }

        $data = Validator::make($input, [
            'url' => ['required', 'string', 'max:255', function (string $attribute, mixed $value, \Closure $fail) {
                try {
                    self::clean((string) $value, $this->address);
                } catch (WebhookException $e) {
                    $fail($e->getMessage());
                }
            }],
            'token' => [$new ? 'required' : 'nullable', 'string', 'max:500', 'regex:/^[\x21-\x7e]+$/'],
            'branches' => ['nullable', 'array', 'max:50'],
            'branches.*' => ['string', 'max:200', 'regex:~^[^\s\x00-\x1f\x7f\^:?\[\\\\]+$~'],
            'tags' => ['boolean'],
        ], [
            'token.regex' => 'This is not a token: it has spaces or letters that a token has not.',
            'branches.*.regex' => 'Write names of branches, with * for anything: main, release/*.',
        ])->validate();

        $url = self::clean($data['url'], $this->address);
        $moved = ! $new && $mirror->url !== $url;

        // The token of one place must not be sent to another because somebody changed the address and forgot it
        if ($moved && blank($data['token'] ?? null)) {
            throw ValidationException::withMessages(['token' => 'The address is another one: write a token for it too.']);
        }

        $mirror->fill(['url' => $url, 'branches' => ($data['branches'] ?? []) === [] ? null : array_values(array_unique($data['branches'])), 'tags' => $data['tags'] ?? true]
            + (blank($data['token'] ?? null) ? [] : ['token' => $data['token']]));

        if (! $new && ! $mirror->isDirty()) {
            return $mirror;
        }

        try {
            $this->remotes->open($repository, $mirror)->heads();
        } catch (MirrorException $e) {
            throw ValidationException::withMessages([str_contains($e->getMessage(), 'token') ? 'token' : 'url' => $e->getMessage()]);
        }

        // Nothing of what Hub knew counts for another place
        $mirror->forceFill(($new || $moved ? ['refs' => [], 'stuck' => null, 'synced_at' => null] : []) + ['error' => null, 'failures' => 0, 'told_at' => null] + ($new ? ['created_by' => $by->id] : []))->save();
        $this->audit->record($new ? AuditAction::MirrorAdded : AuditAction::MirrorChanged, $by, $repository, $mirror->place());
        $this->ask($mirror);

        return $mirror;
    }

    public function remove(GitMirror $mirror, User $by): void
    {
        $mirror->delete();
        $this->audit->record(AuditAction::MirrorRemoved, $by, $mirror->repository, $mirror->place());
    }

    /** What is here takes the place of what is there, where somebody else changed it. */
    public function overwrite(GitMirror $mirror, User $by): void
    {
        $refs = array_column(array_filter($mirror->stuck ?? [], fn (array $stuck) => $stuck['why'] === self::DIVERGED), 'there', 'ref');

        if ($refs === []) {
            throw ValidationException::withMessages(['mirror' => 'Nothing is in the way.']);
        }

        $this->audit->record(AuditAction::MirrorOverwritten, $by, $mirror->repository, $mirror->place(), ['branches' => implode(', ', array_map(self::short(...), array_keys($refs)))]);
        $this->ask($mirror, $refs);
    }

    /** After a push, whatever door it came through. */
    public function pushed(Repository $repository): void
    {
        if (($mirror = $repository->mirror()->first()) !== null) {
            $this->ask($mirror);
        }
    }

    /**
     * Have the worker do it.
     *
     * @param  array<string, string>  $overwrite  refs to write over what a person saw there, each with the object it was
     */
    public function ask(GitMirror $mirror, array $overwrite = []): void
    {
        $mirror->forceFill(['asked_at' => now()])->save();
        SyncMirror::dispatch($mirror->id, $overwrite);
    }

    /**
     * Bring the other side to where this one is.
     *
     * @param  array<string, string>  $overwrite
     */
    public function sync(GitMirror $mirror, array $overwrite = []): void
    {
        try {
            Cache::lock('hub:mirror:'.$mirror->id, 900)->block(30, function () use ($mirror, $overwrite) {
                $this->copy($mirror->refresh(), $overwrite);
            });
        } catch (LockTimeoutException) {
            $mirror->forceFill(['retry_at' => now()->addMinute()])->save();
        } catch (MirrorException $e) {
            $failures = $mirror->failures + 1;
            $mirror->forceFill([
                'asked_at' => null, 'tried_at' => now(), 'error' => $e->getMessage(), 'failures' => $failures,
                'retry_at' => now()->addMinutes(min(360, 5 * 2 ** min($failures, 7))),
            ])->save();
            $this->tell($mirror, $failures >= self::NEWS);
        }
    }

    /** @param  array<string, string>  $overwrite */
    private function copy(GitMirror $mirror, array $overwrite): void
    {
        $repository = $mirror->repository;
        $git = $repository->git();
        $here = Environments::withoutOurs($repository, $git->heads());
        $remote = $this->remotes->open($repository, $mirror);
        $there = $remote->heads();
        $put = $mirror->refs ?? [];
        $refs = $moves = $stuck = [];

        foreach (array_filter($here, $mirror->wants(...), ARRAY_FILTER_USE_KEY) as $ref => $object) {
            $now = $there[$ref] ?? null;

            if ($now === $object) {
                $refs[$ref] = $object;
            } elseif ($now === null || $now === ($put[$ref] ?? null) || $now === ($overwrite[$ref] ?? null) || (str_starts_with($ref, 'refs/heads/') && $git->contains($object, $now))) {
                $moves[$ref] = [$object, $now];
            } else {
                $stuck[$ref] = ['ref' => $ref, 'why' => self::DIVERGED, 'said' => null, 'there' => $now];
            }
        }

        // Gone from here: it goes from there too, unless somebody else has worked on it
        foreach ($put as $ref => $object) {
            if (! isset($here[$ref]) && ($there[$ref] ?? null) === $object) {
                $moves[$ref] = [null, $object];
            }
        }

        // The first branch an empty repository gets is the one GitHub opens on
        $first = 'refs/heads/'.$repository->default_branch;
        $empty = array_filter(array_keys($there), fn (string $ref) => str_starts_with($ref, 'refs/heads/')) === [];
        $calls = $empty && isset($moves[$first]) ? [[$first => $moves[$first]], ...array_chunk(array_diff_key($moves, [$first => true]), self::AT_ONCE, true)] : array_chunk($moves, self::AT_ONCE, true);
        $late = false;

        foreach ($calls as $call) {
            foreach ($remote->push($call, self::TIMEOUT) as $ref => $refusal) {
                if ($refusal === null) {
                    $refs = $moves[$ref][0] === null ? $refs : [$ref => $moves[$ref][0]] + $refs;
                } else {
                    // It moved while Hub was writing: the next look says what to do
                    $late = $late || str_contains($refusal, 'stale info');
                    $stuck[$ref] = ['ref' => $ref, 'why' => self::REFUSED, 'said' => $refusal];
                }
            }

            // What was put there is remembered at once, also if the next call breaks
            $mirror->forceFill(['refs' => $refs + $put])->save();
        }

        ksort($stuck);
        $mirror->forceFill([
            'refs' => $refs + array_intersect_key($put, $stuck), 'stuck' => $stuck === [] ? null : array_values($stuck),
            'error' => null, 'failures' => 0, 'asked_at' => null, 'tried_at' => now(), 'retry_at' => $late ? now()->addMinute() : null,
        ] + ($stuck === [] ? ['synced_at' => now()] : []))->save();
        $this->tell($mirror, $stuck !== [] && ! $late);
    }

    /** Once when it stops, and not again until it has worked in between. */
    private function tell(GitMirror $mirror, bool $stopped): void
    {
        if ($stopped && $mirror->told_at === null) {
            $mirror->forceFill(['told_at' => now()])->save();
            MirrorStopped::dispatch($mirror);
        } elseif (! $stopped && $mirror->error === null && $mirror->told_at !== null) {
            $mirror->forceFill(['told_at' => null])->save();
        }
    }

    /** "main", or "v1.2.0" for a tag. */
    public static function short(string $ref): string
    {
        return (string) preg_replace('~^refs/(heads|tags)/~', '', $ref);
    }

    /**
     * What the pages and the API show. The token is not among it.
     *
     * @return array<string, mixed>
     */
    public static function present(GitMirror $mirror): array
    {
        return [
            'url' => $mirror->url,
            'place' => $mirror->place(),
            'html_url' => (string) preg_replace('/\.git$/', '', $mirror->url),
            'branches' => $mirror->branches,
            'tags' => $mirror->tags,
            'state' => $mirror->state(),
            'error' => $mirror->error,
            'stuck' => array_map(fn (array $stuck) => ['name' => self::short($stuck['ref']), 'tag' => str_starts_with($stuck['ref'], 'refs/tags/'), 'why' => $stuck['why'], 'said' => $stuck['said']], $mirror->stuck ?? []),
            'synced_at' => $mirror->synced_at?->getTimestamp(),
            'tried_at' => $mirror->tried_at?->getTimestamp(),
            'retry_at' => $mirror->retry_at?->getTimestamp(),
            'created_by' => $mirror->createdBy?->name,
            'created_at' => $mirror->created_at?->getTimestamp(),
        ];
    }

    /** The address as Git wants it, or a reason why it cannot be one. */
    private static function clean(string $url, WebhookAddress $address): string
    {
        $url = rtrim(trim($url), '/');
        // The way GitHub writes it for SSH, copied from its page
        $url = (string) preg_replace('~^git@github\.com:~', 'https://github.com/', $url);
        $target = $address->parse($url);
        $path = trim((string) parse_url($url, PHP_URL_PATH), '/');

        if (parse_url($url, PHP_URL_QUERY) !== null || parse_url($url, PHP_URL_FRAGMENT) !== null || preg_match($target['host'] === 'github.com' ? '~^[\w.-]+/[\w.-]+$~' : '~^[\w.\~/-]+$~', $path) !== 1) {
            throw new WebhookException('Write the address of the repository: https://github.com/acme/shop-api.');
        }

        if ($target['host'] === parse_url((string) config('app.url'), PHP_URL_HOST)) {
            throw new WebhookException('This is Hub itself.');
        }

        return str_ends_with($url, '.git') ? $url : $url.'.git';
    }
}
