<?php

namespace App\Http\Controllers;

use App\Enums\PipelineStatus;
use App\Models\PipelineJob;
use App\Models\PipelineRun;
use App\Models\PipelineStep;
use App\Models\Project;
use App\Models\Repository;
use App\Services\Pipelines\PipelineConfig;
use App\Services\Pipelines\PipelineRunner;
use App\Services\Pipelines\PipelineTrigger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * The pipelines of a repository: the list of runs, one run with its jobs
 * and logs, and the buttons that start, cancel and repeat a run.
 */
class PipelineController extends Controller
{
    /** The most of a log sent to the page: the end of it, where the answer usually is. */
    private const LOG_TAIL_BYTES = 256 * 1024;

    public function index(Request $request, Project $project, Repository $repository): Response
    {
        $role = $this->projectRole($request, $project);
        $git = $repository->git();
        $branches = $git->branches();
        $default = in_array($repository->default_branch, $branches, true) ? $repository->default_branch : ($branches[0] ?? null);
        $commit = $default === null ? null : $git->resolveCommit($default);

        return Inertia::render('pipelines/index', RepositoryController::shared($project, $repository, $role) + [
            'enabled' => PipelineTrigger::enabled(),
            'file' => (string) config('hub.pipelines.file'),
            'has_file' => $commit !== null && $git->blob($commit, (string) config('hub.pipelines.file'), 0) !== null,
            'branches' => $branches,
            'default_branch' => $default,
            'runs' => $repository->pipelineRuns()->with('user:id,name')->latest('number')->limit(50)->get()
                ->map(fn (PipelineRun $run) => $this->summary($run)),
        ]);
    }

    /**
     * Run the pipeline of a branch by hand.
     */
    public function store(Request $request, Project $project, Repository $repository, PipelineTrigger $trigger): RedirectResponse
    {
        $this->projectRole($request, $project, 'write');
        abort_unless(PipelineTrigger::enabled(), 409, 'Pipelines are not enabled on this server.');

        $data = $request->validate(['branch' => ['required', 'string', 'max:255']]);
        $git = $repository->git();

        if (! in_array($data['branch'], $git->branches(), true)) {
            throw ValidationException::withMessages(['branch' => 'This branch does not exist.']);
        }

        $run = $trigger->start($repository, $request->user(), $data['branch'], 'branch', (string) $git->resolveCommit($data['branch']), 'manual');

        if ($run === null) {
            throw ValidationException::withMessages(['branch' => 'This branch has no '.config('hub.pipelines.file').' file.']);
        }

        return to_route('pipelines.show', [$project, $repository, $run->number]);
    }

    public function show(Request $request, Project $project, Repository $repository, int $number): Response
    {
        $role = $this->projectRole($request, $project);
        $run = $this->find($repository, $number);
        $config = $run->config === null ? null : PipelineConfig::fromArray($run->config);

        return Inertia::render('pipelines/show', RepositoryController::shared($project, $repository, $role) + [
            'run' => $this->summary($run) + [
                'error' => $run->error,
                'services' => $config?->services ?? [],
                'secrets' => $config?->secrets ?? [],
                'deploy' => array_keys($config?->deploy ?? []),
                'stalled' => $run->status === PipelineStatus::Queued && $run->created_at->lt(now()->subSeconds(30)),
                'jobs' => $run->jobs()->with('steps:id,pipeline_job_id,position,name,command,status,exit_code,started_at,finished_at')->get()->map(fn (PipelineJob $job) => [
                    'id' => $job->id,
                    'stage' => $job->stage,
                    'php' => $job->php,
                    'status' => $job->status->value,
                    'duration' => $this->seconds($job->started_at, $job->finished_at),
                    'steps' => $job->steps->map(fn (PipelineStep $step) => [
                        'id' => $step->id,
                        'name' => $step->name,
                        'command' => $step->command,
                        'setup' => $step->position === 0 && $step->name === PipelineRunner::SETUP,
                        'status' => $step->status->value,
                        'exit_code' => $step->exit_code,
                        'duration' => $this->seconds($step->started_at, $step->finished_at),
                    ]),
                ]),
            ],
        ]);
    }

    /**
     * The log of one step, for the page that follows it while it runs, or as
     * a file with ?download=1.
     */
    public function log(Request $request, Project $project, Repository $repository, int $number, int $step): JsonResponse|HttpResponse
    {
        $this->projectRole($request, $project);
        $run = $this->find($repository, $number);
        $step = PipelineStep::whereKey($step)->whereIn('pipeline_job_id', $run->jobs()->select('id'))->firstOrFail();
        $log = (string) $step->log;

        if ($request->boolean('download')) {
            return response($log, 200, [
                'Content-Type' => 'text/plain; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="'.$repository->slug.'-'.$run->number.'-'.$step->id.'.log"',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        $cut = strlen($log) > self::LOG_TAIL_BYTES;

        return response()->json([
            'status' => $step->status->value,
            'log' => $cut ? mb_strcut($log, strlen($log) - self::LOG_TAIL_BYTES) : $log,
            'cut' => $cut,
        ]);
    }

    /**
     * A queued run is canceled at once. A running one is asked to stop: the
     * runner kills the step it is on and marks the rest.
     */
    public function cancel(Request $request, Project $project, Repository $repository, int $number): RedirectResponse
    {
        $this->projectRole($request, $project, 'write');
        $run = $this->find($repository, $number);

        $canceled = PipelineRun::whereKey($run->id)->where('status', PipelineStatus::Queued->value)
            ->update(['status' => PipelineStatus::Canceled->value, 'finished_at' => now(), 'cancel_requested_at' => now()]);

        if ($canceled === 1) {
            foreach ($run->jobs as $job) {
                $job->steps()->update(['status' => PipelineStatus::Canceled->value]);
                $job->forceFill(['status' => PipelineStatus::Canceled])->save();
            }
        } else {
            PipelineRun::whereKey($run->id)->where('status', PipelineStatus::Running->value)->whereNull('cancel_requested_at')
                ->update(['cancel_requested_at' => now()]);
        }

        return back();
    }

    /**
     * The same commit again, with the .hub.yml it has and the secrets of now.
     */
    public function rerun(Request $request, Project $project, Repository $repository, int $number, PipelineTrigger $trigger): RedirectResponse
    {
        $this->projectRole($request, $project, 'write');
        abort_unless(PipelineTrigger::enabled(), 409, 'Pipelines are not enabled on this server.');

        $run = $this->find($repository, $number);
        abort_if($repository->git()->resolveCommit($run->commit_sha) !== $run->commit_sha, 404);

        $again = $trigger->start($repository, $request->user(), $run->ref, $run->ref_type, $run->commit_sha, 'rerun');
        abort_if($again === null, 404);

        return to_route('pipelines.show', [$project, $repository, $again->number]);
    }

    private function find(Repository $repository, int $number): PipelineRun
    {
        return $repository->pipelineRuns()->where('number', $number)->with('user:id,name')->firstOrFail();
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(PipelineRun $run): array
    {
        return [
            'number' => $run->number,
            'status' => $run->status->value,
            'canceling' => $run->status === PipelineStatus::Running && $run->cancel_requested_at !== null,
            'trigger' => PipelineRun::TRIGGERS[$run->trigger] ?? $run->trigger,
            'ref' => $run->ref,
            'ref_type' => $run->ref_type,
            'commit' => ['sha' => $run->commit_sha, 'short' => substr($run->commit_sha, 0, 7), 'subject' => $run->commit_subject, 'author' => $run->commit_author],
            'by' => $run->user?->name,
            'created_at' => $run->created_at->timestamp,
            'duration' => $run->duration(),
            'invalid' => $run->config === null,
        ];
    }

    private function seconds(?\DateTimeInterface $from, ?\DateTimeInterface $to): ?int
    {
        return $from === null ? null : (int) abs(($to ?? now())->getTimestamp() - $from->getTimestamp());
    }
}
