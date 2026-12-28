<?php

namespace App\Services\Deployments;

use App\Enums\DeploymentKind;
use App\Enums\DeploymentStatus;
use App\Enums\PipelineStatus;
use App\Events\DeploymentChanged;
use App\Jobs\AdvanceDeployment;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\PipelineRun;
use App\Models\Preview;
use App\Models\Secret;
use App\Models\Server;
use App\Services\Security\SecurityScans;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Takes a release from the gates to the server, one short step at a time.
 *
 * Cipi deploys the last commit of a branch. For a commit that was approved to
 * be the one that goes out, Hub keeps a branch of its own for each
 * environment, points it at that commit, and has the server deploy it.
 */
final class Deployer
{
    /** Seconds between two questions to the server. */
    private const PACE = 5;

    /** Minutes a server may stay silent, and a release may take, before Hub gives up on it. */
    private const SILENCE = 10;

    private const LONGEST = 90;

    private const SCAN = 30;

    /** Times an application is asked whether it answers before its release counts as broken. */
    private const TRIES = 3;

    public function __construct(private readonly SecurityScans $scans, private readonly Environments $environments) {}

    public function soon(Deployment $deployment, int $seconds = 0): void
    {
        AdvanceDeployment::dispatch($deployment->id)->delay($seconds === 0 ? null : now()->addSeconds($seconds))->afterCommit();
    }

    /** Do the next thing. Called again and again, until the release is over. */
    public function advance(Deployment $deployment): void
    {
        $lock = Cache::lock('hub-deployment-'.$deployment->id, 180);

        if (! $lock->get()) {
            return;
        }

        try {
            $deployment->refresh();
            $before = $deployment->status;

            match ($deployment->status) {
                DeploymentStatus::Checking => $this->check($deployment),
                DeploymentStatus::Queued => $this->begin($deployment),
                DeploymentStatus::Running => $this->proceed($deployment),
                default => null,
            };

            // The gates are open: no reason to wait for the next turn
            if ($before === DeploymentStatus::Checking && $deployment->status === DeploymentStatus::Queued) {
                $this->begin($deployment);
            }
        } catch (Throwable $e) {
            report($e);
            $this->finish($deployment, DeploymentStatus::Failed, 'Hub could not go on with this release. The log of Hub says why.');
        } finally {
            $lock->release();
        }

        if (in_array($deployment->status, [DeploymentStatus::Checking, DeploymentStatus::Running], true)) {
            $this->soon($deployment, self::PACE);
        }
    }

    /** What the pipeline and the scan say of the commit. */
    private function check(Deployment $deployment): void
    {
        $repository = $deployment->repository;
        $environment = $deployment->environment;
        $deployment->advanced_at = now();

        // It ran there before: it passed these already, and going back must not depend on an advisory of today
        if ($deployment->trigger === 'manual' && $environment->deployments()->where('commit_sha', $deployment->commit_sha)->where('status', DeploymentStatus::Succeeded)->exists()) {
            $deployment->step('pipeline', 'Pipeline', 'skipped', 'This commit was live here before');
            $this->ask($deployment);

            return;
        }

        // One that somebody canceled says nothing about the code: the one before it does
        $runs = PipelineRun::where('repository_id', $repository->id)->where('commit_sha', $deployment->commit_sha)->latest('id');
        $run = (clone $runs)->where('status', '!=', PipelineStatus::Canceled)->first() ?? $runs->first();

        if ($run?->status !== PipelineStatus::Passed) {
            if ($run?->isActive()) {
                $deployment->step('pipeline', 'Pipeline', 'running', 'Pipeline #'.$run->number.' is not over yet');
                $deployment->save();

                return;
            }

            $deployment->step('pipeline', 'Pipeline', 'failed', $run === null ? 'This commit has no pipeline' : 'Pipeline #'.$run->number.' did not pass');
            $this->finish($deployment, DeploymentStatus::Blocked, $run === null ? 'Only a commit whose pipeline passed goes out, and this one has none.' : 'The pipeline of this commit did not pass.');

            return;
        }

        $deployment->pipeline_run_id = $run->id;
        $deployment->step('pipeline', 'Pipeline', 'done', 'Pipeline #'.$run->number.' passed');

        $since = $deployment->pullRequest?->base_sha;
        $scan = $this->scans->ask($repository, $deployment->commit_sha);
        $findings = $this->scans->open($repository, $deployment->commit_sha, $since);

        if ($findings === null) {
            if (($scan->finished_at !== null && $since === null) || $deployment->created_at->lt(now()->subMinutes(self::SCAN))) {
                $deployment->step('scan', 'Security scan', 'failed', 'The scan did not end');
                $this->finish($deployment, DeploymentStatus::Blocked, 'The security scan of this commit did not end, so nobody knows what is in it. Scan the repository again, then deploy.');

                return;
            }

            $deployment->step('scan', 'Security scan', 'running', 'Hub is looking at the files');
            $deployment->save();

            return;
        }

        $stopping = SecurityScans::stopping($findings);

        if ($stopping !== []) {
            $count = count($stopping);
            $deployment->step('scan', 'Security scan', 'failed', $count === 1 ? $stopping[0]['title'] : $count.' problems, high or worse');
            $this->finish($deployment, DeploymentStatus::Blocked, ($count === 1 ? 'This commit has a problem of security, high or worse: '.$stopping[0]['title'].'.' : 'This commit has '.$count.' problems of security, high or worse.').' Fix it, or dismiss it with a reason, then deploy.');

            return;
        }

        $deployment->step('scan', 'Security scan', 'done', 'Nothing high or worse');
        $this->ask($deployment);
    }

    private function ask(Deployment $deployment): void
    {
        if ($deployment->pull_request_id === null && $deployment->environment->asksFirst()) {
            if ($deployment->decided_by === null) {
                $deployment->step('approval', 'Approval', 'running', 'An owner or a maintainer has to say yes');
                $deployment->status = DeploymentStatus::Waiting;
                $deployment->save();
                rescue(fn () => DeploymentChanged::dispatch($deployment, 'waiting'));

                return;
            }

            $deployment->step('approval', 'Approval', 'done');
        }

        $deployment->status = DeploymentStatus::Queued;
        $deployment->save();
    }

    /** Its turn: nothing else runs there, and nobody paused it. */
    private function begin(Deployment $deployment): void
    {
        $environment = $deployment->environment->refresh();

        // Two that look at the same moment would both find the place free
        $goes = Cache::lock('hub-environment-'.$environment->id, 30)->block(20, function () use ($deployment, $environment) {
            $busy = Deployment::where('environment_id', $environment->id)->where('pull_request_id', $deployment->pull_request_id)->where('status', DeploymentStatus::Running)->exists();

            if ($busy || ($environment->paused_at !== null && $deployment->kind === DeploymentKind::Deploy)) {
                return false;
            }

            // Somebody canceled it in the meantime
            return Deployment::whereKey($deployment->id)->where('status', DeploymentStatus::Queued)
                ->update(['status' => DeploymentStatus::Running, 'phase' => 'prepare', 'started_at' => now(), 'advanced_at' => now()]) === 1;
        });

        if (! $goes) {
            return;
        }

        $deployment->refresh();
        $deployment->step('prepare', 'Get ready', 'running');
        $deployment->save();
        rescue(fn () => DeploymentChanged::dispatch($deployment, 'started'));
        $this->proceed($deployment);
    }

    private function proceed(Deployment $deployment): void
    {
        if ($deployment->started_at->lt(now()->subMinutes(self::LONGEST))) {
            $this->fail($deployment, 'It took more than '.self::LONGEST.' minutes. Look at the application on the server.');

            return;
        }

        $server = Environments::server($deployment->environment);

        if ($server === null) {
            $this->fail($deployment, Environments::noServer($deployment->settings['server']));

            return;
        }

        try {
            $cipi = new Cipi($server, $deployment->decidedBy ?? $deployment->user);

            match ($deployment->phase) {
                'prepare' => $this->prepare($deployment, $server, $cipi),
                'create' => $this->created($deployment, $cipi),
                'branch' => $this->branched($deployment, $cipi),
                'deploy', 'back' => $this->deployed($deployment, $cipi),
                'health' => $this->answers($deployment, $cipi),
                'smoke' => $this->smoked($deployment, $cipi),
                'undo' => $this->undone($deployment, $cipi),
                default => $this->fail($deployment, 'Hub does not know how to go on from here.'),
            };

            $deployment->advanced_at = now();
            $deployment->save();
        } catch (CipiException $e) {
            // A server that restarts, or is busy, is asked again: what it does goes on without us
            if ($e->isPassing() && $deployment->advanced_at->gt(now()->subMinutes(self::SILENCE))) {
                return;
            }

            $this->fail($deployment, $e->getMessage());
        }
    }

    /** Everything that has to be true, and in place, before the server is told to go. */
    private function prepare(Deployment $deployment, Server $server, Cipi $cipi): void
    {
        $environment = $deployment->environment;
        $settings = $deployment->settings;
        $pull = $deployment->pullRequest;

        if ($deployment->kind === DeploymentKind::Deploy) {
            $missing = array_diff(DeploySection::secrets($settings['env']), Secret::where('project_id', $environment->repository->project_id)->pluck('name')->all());

            if ($missing !== []) {
                $this->fail($deployment, 'This project has no secret named '.implode(', ', array_unique($missing)).'. A maintainer adds it in the secrets of the project.');

                return;
            }
        }

        $problem = $this->environments->look($environment);

        if ($problem !== null) {
            $this->fail($deployment, $problem);

            return;
        }

        if (! $this->point($deployment, $deployment->commit_sha)) {
            $this->fail($deployment, 'Hub cannot move its branch '.$environment->branch($pull).' in this repository. Is there a branch called '.rtrim(Environment::BRANCHES, '/').'?');

            return;
        }

        if ($pull === null) {
            $this->release($deployment, $cipi, (string) $environment->app['branch'], 'https://'.$environment->app['domain']);

            return;
        }

        $preview = Preview::firstOrCreate(['environment_id' => $environment->id, 'pull_request_id' => $pull->id], ['server_id' => $server->id]);

        if ($preview->app === null && ($made = $cipi->previewOf($settings['app'], $environment->branch($pull))) !== null) {
            $preview->forceFill(['server_id' => $server->id, 'app' => $made['app'], 'url' => $made['url']])->save();
        }

        if ($preview->app !== null && $cipi->app($preview->app) !== null) {
            $deployment->app = $preview->app;
            $this->release($deployment, $cipi, $environment->branch($pull), (string) $preview->url);

            return;
        }

        $preview->forceFill(['server_id' => $server->id, 'app' => null, 'url' => null])->save();
        $deployment->step('prepare', 'Get ready', 'done');
        $deployment->step('create', 'Create the preview', 'running');
        $deployment->job = $cipi->createPreview($settings['app'], $environment->branch($pull), $settings['database']);
        $deployment->phase = 'create';
    }

    private function created(Deployment $deployment, Cipi $cipi): void
    {
        $job = $this->job($deployment, $cipi, 'create');

        if ($job === null) {
            return;
        }

        $environment = $deployment->environment;
        $made = isset($job['result']['preview']) ? ['app' => (string) $job['result']['preview'], 'url' => (string) ($job['result']['url'] ?? '')] : $cipi->previewOf($deployment->settings['app'], $environment->branch($deployment->pullRequest));

        if (! $job['ok'] || $made === null) {
            $this->fail($deployment, 'The server could not create the preview.');

            return;
        }

        Preview::where('environment_id', $environment->id)->where('pull_request_id', $deployment->pull_request_id)->update($made);
        $deployment->step('create', 'Create the preview', 'done', $made['app']);
        $deployment->app = $made['app'];
        $this->release($deployment, $cipi, $environment->branch($deployment->pullRequest), $made['url']);
    }

    /** The settings of the application, then the deploy itself. */
    private function release(Deployment $deployment, Cipi $cipi, string $branch, string $url): void
    {
        $settings = $deployment->settings;
        $deployment->url = $url;
        $deployment->from_release = self::live($cipi->releases($deployment->app, 5))['release'] ?? null;

        if ($deployment->kind === DeploymentKind::Rollback) {
            $deployment->step('prepare', 'Get ready', 'done');
            $deployment->step('back', 'Go back', 'running');
            $deployment->job = $cipi->rollback($deployment->app);
            $deployment->phase = 'back';

            return;
        }

        if ($settings['env'] !== []) {
            $cipi->setEnv($deployment->app, $this->values($deployment));
            $deployment->step('env', 'Write the .env', 'done', implode(', ', array_keys($settings['env'])));
        }

        if ($settings['health'] !== null) {
            $cipi->setHealth($deployment->app, rtrim($url, '/').$settings['health']);
        }

        $deployment->step('prepare', 'Get ready', 'done');
        $wanted = $deployment->environment->branch($deployment->pullRequest);

        if ($branch !== $wanted && ($job = $cipi->setBranch($deployment->app, $wanted)) !== null) {
            $deployment->job = $job;
            $deployment->phase = 'branch';

            return;
        }

        $this->go($deployment, $cipi);
    }

    private function branched(Deployment $deployment, Cipi $cipi): void
    {
        $job = $this->job($deployment, $cipi, 'prepare');

        if ($job === null) {
            return;
        }

        $job['ok'] ? $this->go($deployment, $cipi) : $this->fail($deployment, 'The server could not move the application to the branch of Hub.');
    }

    private function go(Deployment $deployment, Cipi $cipi): void
    {
        $deployment->step('deploy', 'Deploy', 'running');
        $deployment->job = $cipi->deploy($deployment->app);
        $deployment->phase = 'deploy';
    }

    /** The job ended. What is live is what the server says, not what it was told to do. */
    private function deployed(Deployment $deployment, Cipi $cipi): void
    {
        [$key, $label] = $deployment->phase === 'back' ? ['back', 'Go back'] : ['deploy', 'Deploy'];
        $job = $this->job($deployment, $cipi, $key);

        if ($job === null) {
            return;
        }

        $live = self::live($cipi->releases($deployment->app, 5));
        $changed = $live !== null && $live['release'] !== $deployment->from_release;

        if ($job['ok'] && $changed && ($live['commit'] === null || str_starts_with($deployment->commit_sha, $live['commit']))) {
            $deployment->release = $live['release'];
            $deployment->step($key, $label, 'done', 'Release '.$live['release']);
            $this->next($deployment, 'health');

            return;
        }

        $why = match (true) {
            ! $job['ok'] && $changed => 'The deploy failed after the new release went live.',
            ! $job['ok'] => 'The deploy failed. The release of before is still there.',
            ! $changed => 'The server says it is done, and the release of before is still there.',
            default => 'The server says it is done, and what is live is another commit: '.substr($live['commit'], 0, 7).'.',
        };
        $deployment->step($key, $label, 'failed', $why);

        if ($changed && ! $job['ok'] && $key === 'deploy') {
            $deployment->release = $live['release'];
            $this->undoOrFail($deployment, $why);

            return;
        }

        $this->fail($deployment, $why);
    }

    /** From here on the new release has the traffic: what follows says whether it keeps it. */
    private function next(Deployment $deployment, string $phase): void
    {
        $settings = $deployment->settings;
        $smokes = $settings['smoke'] !== null && $deployment->kind === DeploymentKind::Deploy;

        $deployment->job = null;

        if ($phase === 'health' && $settings['health'] !== null) {
            $deployment->step('health', 'Does it answer?', 'running', $settings['health']);
            $deployment->phase = 'health';
        } elseif ($phase !== 'over' && $smokes) {
            $deployment->step('smoke', 'Smoke test', 'running', 'php artisan '.$settings['smoke']);
            $deployment->phase = 'smoke';
        } else {
            $this->finish($deployment, DeploymentStatus::Succeeded);
        }
    }

    private function answers(Deployment $deployment, Cipi $cipi): void
    {
        $health = $cipi->health($deployment->app);
        $path = $deployment->settings['health'];

        if ($health['ok']) {
            $deployment->step('health', 'Does it answer?', 'done', $path.' answers');
            $this->next($deployment, 'smoke');

            return;
        }

        // A cache that warms up is not a release that is broken
        $try = 1 + (int) $deployment->job;
        $deployment->job = (string) $try;
        $got = $path.' answers '.($health['got'] === '' || $health['got'] === '000' ? 'nothing' : 'HTTP '.$health['got']);

        if ($try < self::TRIES) {
            $deployment->step('health', 'Does it answer?', 'running', $got.', asking again');

            return;
        }

        $deployment->step('health', 'Does it answer?', 'failed', $got);
        $this->undoOrFail($deployment, 'The new release does not work: '.$got.'.');
    }

    private function smoked(Deployment $deployment, Cipi $cipi): void
    {
        if ($deployment->job === null) {
            $deployment->job = $cipi->artisan($deployment->app, $deployment->settings['smoke']);

            return;
        }

        $job = $this->job($deployment, $cipi, 'smoke');

        if ($job === null) {
            return;
        }

        $deployment->step('smoke', 'Smoke test', $job['ok'] ? 'done' : 'failed', 'php artisan '.$deployment->settings['smoke']);
        $job['ok'] ? $this->next($deployment, 'over') : $this->undoOrFail($deployment, 'The smoke test failed on the new release.');
    }

    /** The new release is live and does not work. */
    private function undoOrFail(Deployment $deployment, string $why): void
    {
        $deployment->error = $why;

        if ($deployment->kind === DeploymentKind::Rollback || ! $deployment->settings['rollback'] || $deployment->from_release === null) {
            $this->isLive($deployment);
            $this->fail($deployment, $why.($deployment->from_release === null ? ' There is no release before it to go back to.' : ' It is still live: roll back, or deploy a fix.'));

            return;
        }

        $deployment->phase = 'undo';
        $deployment->job = null;
        $deployment->step('undo', 'Go back', 'running', 'To release '.$deployment->from_release);
    }

    private function undone(Deployment $deployment, Cipi $cipi): void
    {
        if ($deployment->job === null) {
            $deployment->job = $cipi->rollback($deployment->app);

            return;
        }

        $job = $this->job($deployment, $cipi, 'undo');

        if ($job === null) {
            return;
        }

        if (! $job['ok']) {
            $deployment->step('undo', 'Go back', 'failed');
            $this->isLive($deployment);
            $this->fail($deployment, $deployment->error.' Going back failed too: look at the application on the server now.');

            return;
        }

        $deployment->step('undo', 'Go back', 'done', 'Release '.$deployment->from_release.' is live again');
        $live = $deployment->pull_request_id === null ? $deployment->environment->live_commit : null;

        // Whoever deploys by hand on the server gets what is live, and not what was taken back
        if ($live !== null) {
            $this->point($deployment, $live);
        }

        $this->finish($deployment, DeploymentStatus::RolledBack, $deployment->error);
    }

    /**
     * How the job of now goes. Null while it goes.
     *
     * @return array{ok: bool, result: array<string, mixed>}|null
     */
    private function job(Deployment $deployment, Cipi $cipi, string $key): ?array
    {
        $job = $cipi->jobStatus((string) $deployment->job);
        $deployment->keepLog($key, $job['output'], array_values($this->values($deployment, onlySecrets: true)));

        return in_array($job['status'], ['pending', 'running'], true) ? null : ['ok' => $job['status'] === 'completed', 'result' => $job['result']];
    }

    /**
     * What goes in the .env, with the secrets in their place.
     *
     * @return array<string, string>
     */
    private function values(Deployment $deployment, bool $onlySecrets = false): array
    {
        $env = $deployment->settings['env'];
        $names = DeploySection::secrets($env);
        $secrets = $names === [] ? [] : Secret::where('project_id', $deployment->repository->project_id)->whereIn('name', $names)->get()->mapWithKeys(fn (Secret $secret) => [$secret->name => (string) $secret->value])->all();
        $values = array_map(fn (string $name) => $secrets[$name] ?? '', $names);

        return $onlySecrets ? $values : $values + $env;
    }

    private function point(Deployment $deployment, string $commit): bool
    {
        $git = $deployment->repository->git();
        $branch = $deployment->environment->branch($deployment->pullRequest);
        $now = $git->branchCommit($branch);

        return $now === $commit || $git->moveRef('refs/heads/'.$branch, $commit, $now);
    }

    /**
     * The release that has the traffic: the last one that went well.
     *
     * @param  list<array<string, mixed>>  $releases
     * @return array{release: string, commit: string|null}|null
     */
    private static function live(array $releases): ?array
    {
        foreach ($releases as $release) {
            // One that failed after the switch is live too, and says which release it left
            if (isset($release['release']) && (($release['result'] ?? null) === 'ok' || $release['release'] !== ($release['from_release'] ?? $release['release']))) {
                $commit = strtolower((string) ($release['commit'] ?? ''));

                return ['release' => (string) $release['release'], 'commit' => preg_match('/^[0-9a-f]{7,64}$/', $commit) === 1 ? $commit : null];
            }
        }

        return null;
    }

    private function fail(Deployment $deployment, string $why): void
    {
        foreach ($deployment->steps ?? [] as $step) {
            if ($step['state'] === 'running') {
                $deployment->step($step['key'], $step['label'], 'failed', $step['text']);
            }
        }

        $this->finish($deployment, DeploymentStatus::Failed, $why);
    }

    private function isLive(Deployment $deployment): void
    {
        $where = $deployment->pull_request_id === null
            ? $deployment->environment
            : Preview::where('environment_id', $deployment->environment_id)->where('pull_request_id', $deployment->pull_request_id)->first();
        $where?->forceFill(['live_commit' => $deployment->commit_sha, 'live_release' => $deployment->release, 'live_at' => now()] + ($where instanceof Environment ? ['live_deployment_id' => $deployment->id] : []))->save();
    }

    public function finish(Deployment $deployment, DeploymentStatus $status, ?string $error = null): void
    {
        if ($status === DeploymentStatus::Succeeded) {
            $this->isLive($deployment);
        }

        $deployment->forceFill(['status' => $status, 'error' => $error, 'phase' => null, 'job' => null, 'finished_at' => now(), 'advanced_at' => now()])->save();
        rescue(fn () => DeploymentChanged::dispatch($deployment, 'finished'));

        // The one behind it
        $next = Deployment::where('environment_id', $deployment->environment_id)->where('pull_request_id', $deployment->pull_request_id)->where('status', DeploymentStatus::Queued)->oldest('id')->first();

        if ($next !== null) {
            $this->soon($next);
        }
    }

    /**
     * Pick up what a restart of the worker left behind.
     */
    public function pickUp(): int
    {
        $left = Deployment::whereIn('status', [DeploymentStatus::Checking, DeploymentStatus::Queued, DeploymentStatus::Running])
            ->where(fn ($query) => $query->whereNull('advanced_at')->orWhere('advanced_at', '<', now()->subMinutes(2)))->where('updated_at', '<', now()->subMinute())->get();
        $left->each(fn (Deployment $deployment) => $this->soon($deployment));

        return $left->count();
    }
}
