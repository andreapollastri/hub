<?php

namespace App\Services\Deployments;

use App\Enums\AuditAction;
use App\Jobs\AskServer;
use App\Models\BranchRule;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\FormerAddress;
use App\Models\Project;
use App\Models\Repository;
use App\Models\Server;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Pipelines\PipelineConfig;
use App\Services\Pipelines\PipelineConfigException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The environments of a repository: read from its .hub.yml, tied to an
 * application on a server, and stopped or slowed down by its people.
 */
final class Environments
{
    public function __construct(private readonly AuditLog $audit) {}

    /**
     * Read them again: the default branch moved, or is another one.
     */
    public function read(Repository $repository): void
    {
        $wanted = $this->wanted($repository);

        if ($wanted === null) {
            return;
        }

        $kept = $repository->environments()->get()->keyBy('name');
        $new = [];

        foreach (array_keys($wanted) as $position => $name) {
            $environment = $kept->pull($name) ?? $repository->environments()->make(['name' => $name]);
            $moved = $environment->exists && [$environment->settings['server'], $environment->settings['app']] !== [$wanted[$name]['server'], $wanted[$name]['app']];
            $environment->fill(['settings' => $wanted[$name], 'position' => $position]);
            $environment->gone_at = null;

            if ($moved) {
                // Another application: nothing Hub knows about the old one is true of it
                $environment->forceFill(['app' => null, 'app_error' => null, 'checked_at' => null, 'live_commit' => null, 'live_release' => null, 'live_at' => null, 'live_deployment_id' => null]);
            }

            $environment->save();

            if ($environment->wasRecentlyCreated || $moved) {
                $new[] = $environment->settings['server'];
            }
        }

        // Whoever opens the page finds out whether the application is there, before the first release does
        Server::whereIn('name', $new)->pluck('id')->each(fn (int $id) => AskServer::dispatch($id)->afterCommit());

        // One that is not in the file any more keeps its history, and nothing goes there
        foreach ($kept as $environment) {
            $environment->deployments()->exists()
                ? $environment->forceFill(['gone_at' => $environment->gone_at ?? now()])->save()
                : $environment->delete();
        }
    }

    /**
     * @return array<string, array<string, mixed>>|null null when the file cannot be read: what was true stays true until it can
     */
    private function wanted(Repository $repository): ?array
    {
        $git = $repository->git();
        $commit = $repository->default_branch === null ? null : $git->branchCommit($repository->default_branch);
        $file = $commit === null ? null : $git->blob($commit, (string) config('hub.pipelines.file'), PipelineConfig::MAX_BYTES + 1);

        if ($file === null) {
            return [];
        }

        try {
            return is_string($file['content']) ? PipelineConfig::parse($file['content'])->deploy : null;
        } catch (PipelineConfigException) {
            return null;
        }
    }

    /**
     * Nobody pushes to the branches Hub moves: whoever could would choose what
     * goes to production.
     */
    public static function guard(Repository $repository): ?BranchRule
    {
        if (! $repository->environments()->exists()) {
            return null;
        }

        return new BranchRule(['pattern' => Environment::BRANCHES.'*', 'push' => BranchRule::NOBODY, 'merge' => BranchRule::NOBODY]);
    }

    /**
     * Take the branches of Hub out of a list of refs: when it moves one while
     * somebody pushes, it is not that person who moved it.
     *
     * @param  array<string, string>  $refs
     * @return array<string, string>
     */
    public static function withoutOurs(Repository $repository, array $refs): array
    {
        return self::guard($repository) === null ? $refs : array_filter($refs, fn (string $ref) => ! str_starts_with($ref, 'refs/heads/'.Environment::BRANCHES), ARRAY_FILTER_USE_KEY);
    }

    /** The server an environment names, when its project may use it. */
    public static function server(Environment $environment): ?Server
    {
        $server = $environment->server();

        return $server?->isOpenTo($environment->repository->project) ? $server : null;
    }

    public static function noServer(string $name): string
    {
        return 'There is no server called '.$name.' for this project. An administrator adds it, or opens it to the project, under Cipi servers.';
    }

    /**
     * Ask the server about the application of an environment, and say why
     * nothing can be deployed to it. Null when everything is in order.
     *
     * An application of another repository is refused: otherwise a line in a
     * file would be enough to write over somebody else's.
     */
    public function look(Environment $environment): ?string
    {
        $settings = $environment->settings;
        $server = self::server($environment);
        $app = null;

        try {
            $problem = match (true) {
                $server === null => self::noServer($settings['server']),
                ($app = (new Cipi($server))->app($settings['app'])) === null => 'There is no application called '.$settings['app'].' on '.$server->name.'.',
                ! self::isFrom((string) ($app['repository'] ?? ''), $environment->repository) => 'The application '.$settings['app'].' on '.$server->name.' does not come from this repository.',
                default => null,
            };
        } catch (CipiException $e) {
            $problem = $e->getMessage();
        }

        $environment->forceFill([
            'app' => $app === null ? ($problem === null ? null : $environment->app) : [
                'domain' => (string) ($app['domain'] ?? ''), 'php' => (string) ($app['php'] ?? ''), 'branch' => (string) ($app['branch'] ?? ''),
                'type' => (string) ($app['type'] ?? $app['kind'] ?? ''), 'suspended' => (bool) ($app['suspended'] ?? false),
            ],
            'app_error' => $problem, 'checked_at' => now(),
        ])->save();

        return $problem;
    }

    /** Whether an address, as the server has it, is the one of this repository, now or under a name it had. */
    public static function isFrom(string $address, Repository $repository): bool
    {
        if (preg_match('~^(?:https?://|ssh://)?(?:[^@/\s]+@)?([^/:\s]+)(?::\d+)?[:/](?:.*/)?([^/]+)/([^/]+?)(?:\.git)?/?$~i', trim($address), $part) !== 1) {
            return false;
        }

        return strcasecmp($part[1], (string) parse_url((string) config('app.url'), PHP_URL_HOST)) === 0
            && FormerAddress::findRepository($part[2], $part[3])?->is($repository) === true;
    }

    /**
     * What is live there now, also when Hub was not the one to put it there.
     */
    public function refresh(Environment $environment): void
    {
        if ($environment->isForPulls() || $this->look($environment) !== null) {
            return;
        }

        try {
            $release = (new Cipi(self::server($environment)))->releases($environment->settings['app'], 1)[0] ?? null;
        } catch (CipiException) {
            return;
        }

        // While Hub deploys, it is the deploy that says what is live
        if ($release === null || $environment->deployments()->where('status', 'running')->exists()) {
            return;
        }

        $number = isset($release['release']) ? (string) $release['release'] : null;

        if (($release['result'] ?? null) === 'ok' && $number !== null && $number !== $environment->live_release) {
            $commit = $environment->repository->git()->resolveCommit((string) ($release['commit'] ?? '-'));
            $environment->forceFill([
                'live_release' => $number, 'live_commit' => $commit, 'live_deployment_id' => null,
                'live_at' => isset($release['finished_at']) ? Carbon::parse($release['finished_at']) : now(),
            ])->save();
        }
    }

    /**
     * Make the application an environment names, on its server.
     *
     * @param  array<string, mixed>  $input  domain, php, database
     */
    public function createApp(Environment $environment, array $input, User $by): void
    {
        $data = Validator::make($input, [
            'domain' => ['required', 'string', 'max:190', 'regex:/^([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}$/'],
            'php' => ['nullable', 'string', 'regex:/^\d\.\d$/'],
            'database' => ['nullable', 'in:mariadb,mysql,pgsql'],
        ], ['domain.regex' => 'Write a domain in small letters: shop.example.com.'])->validate();

        $server = self::server($environment) ?? throw ValidationException::withMessages(['domain' => 'There is no such server for this project.']);

        if ($environment->app_job !== null) {
            throw ValidationException::withMessages(['domain' => 'It is being created already.']);
        }

        try {
            $job = (new Cipi($server, $by))->createApp(array_filter([
                'user' => $environment->settings['app'],
                'domain' => $data['domain'],
                'repository' => $environment->repository->cloneUrl(),
                'branch' => $environment->isForPulls() ? $environment->repository->default_branch : $this->point($environment),
                'php' => $data['php'] ?? null,
                'engine' => $data['database'] ?? null,
                'env' => $environment->name,
            ], fn ($value) => $value !== null));
        } catch (CipiException $e) {
            throw ValidationException::withMessages(['domain' => $e->getMessage()]);
        }

        $environment->forceFill(['app_job' => $job, 'app_error' => null])->save();
        $this->audit->record(AuditAction::ApplicationCreated, $by, $environment->repository, $environment->settings['app'].' on '.$server->name, ['environment' => $environment->name, 'domain' => $data['domain']]);
    }

    /** The branch of an environment has to be there before the server looks for it. */
    private function point(Environment $environment): string
    {
        $git = $environment->repository->git();
        $branch = $environment->branch();

        if ($git->branchCommit($branch) === null) {
            $head = $git->branchCommit((string) $environment->repository->default_branch);

            if ($head === null || ! $git->moveRef('refs/heads/'.$branch, $head, null)) {
                throw ValidationException::withMessages(['domain' => 'Hub cannot make the branch '.$branch.' in this repository.']);
            }
        }

        return $branch;
    }

    /** Whether the application that was asked for is there. What the job prints has passwords in it: only how it ended is kept. */
    public function followApp(Environment $environment): void
    {
        $server = self::server($environment);

        if ($environment->app_job === null || $server === null) {
            $environment->forceFill(['app_job' => null])->save();

            return;
        }

        try {
            $job = (new Cipi($server))->jobStatus($environment->app_job);
        } catch (CipiException $e) {
            if (! $e->isPassing()) {
                $environment->forceFill(['app_job' => null, 'app_error' => $e->getMessage()])->save();
            }

            return;
        }

        if (! in_array($job['status'], ['pending', 'running'], true)) {
            $environment->forceFill(['app_job' => null])->save();
            $this->refresh($environment);

            if ($job['status'] !== 'completed' && $environment->app === null) {
                $environment->forceFill(['app_error' => self::said($job['output'], 'The server could not create the application.')])->save();
            }
        }
    }

    /** The errors in what a job printed, and not the rest: that has the passwords of the application. */
    private static function said(string $output, string $else): string
    {
        preg_match_all('/^\s*\[ERROR\]\s*(.+)$/m', (string) preg_replace('/\e\[[0-9;?]*[A-Za-z]/', '', mb_scrub($output)), $errors);

        return $errors[1] === [] ? $else : Str::limit(implode(' ', $errors[1]), 300);
    }

    /**
     * What its people decide in Hub, whatever the file says.
     *
     * @param  array<string, mixed>  $input  always_ask, paused, why
     */
    public function update(Environment $environment, array $input, User $by): void
    {
        $data = Validator::make($input, ['always_ask' => ['sometimes', 'boolean'], 'paused' => ['sometimes', 'boolean'], 'why' => ['nullable', 'string', 'max:200']])->validate();
        $changes = [];

        if (isset($data['always_ask']) && $environment->always_ask !== (bool) $data['always_ask']) {
            $environment->always_ask = (bool) $data['always_ask'];
            $changes[] = $environment->always_ask ? 'always asks for an approval' : 'follows the file about approvals';
        }

        if (isset($data['paused']) && ($environment->paused_at !== null) !== (bool) $data['paused']) {
            $environment->forceFill($data['paused']
                ? ['paused_at' => now(), 'paused_by' => $by->id, 'paused_why' => $data['why'] ?? null]
                : ['paused_at' => null, 'paused_by' => null, 'paused_why' => null]);
            $changes[] = $data['paused'] ? 'paused'.(($data['why'] ?? null) === null ? '' : ': '.$data['why']) : 'open again';
        }

        if ($changes === []) {
            return;
        }

        $environment->save();
        $this->audit->record(AuditAction::EnvironmentChanged, $by, $environment->repository, $environment->name, ['now' => implode(', ', $changes)]);

        if ($environment->paused_at === null) {
            // The one that waited for this goes
            $environment->deployments()->where('status', 'queued')->get()->each(fn (Deployment $deployment) => app(Deployer::class)->soon($deployment));
        }
    }

    /**
     * The servers a project may use, by name.
     *
     * @return list<string>
     */
    public static function serversOf(Project $project): array
    {
        return Server::orderBy('name')->get()->filter(fn (Server $server) => $server->isOpenTo($project))->pluck('name')->values()->all();
    }
}
