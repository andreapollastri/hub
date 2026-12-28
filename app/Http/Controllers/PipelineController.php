<?php

namespace App\Http\Controllers;

use App\Enums\PipelineStatus;
use App\Models\Deployment;
use App\Models\PipelineArtifact;
use App\Models\PipelineJob;
use App\Models\PipelineNote;
use App\Models\PipelineRun;
use App\Models\PipelineSchedule;
use App\Models\PipelineStep;
use App\Models\Project;
use App\Models\Repository;
use App\Services\Deployments\DeploymentView;
use App\Services\Pipelines\PipelineConfig;
use App\Services\Pipelines\PipelineRunner;
use App\Services\Pipelines\PipelineTrigger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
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
        $branches = $repository->branches();
        $default = in_array($repository->default_branch, $branches, true) ? $repository->default_branch : ($branches[0] ?? null);
        $commit = $default === null ? null : $git->resolveCommit($default);

        return Inertia::render('pipelines/index', RepositoryController::shared($project, $repository, $role) + [
            'enabled' => PipelineTrigger::enabled(),
            'file' => (string) config('hub.pipelines.file'),
            'has_file' => $commit !== null && $git->blob($commit, (string) config('hub.pipelines.file'), 0) !== null,
            'branches' => $branches,
            'default_branch' => $default,
            'schedules' => PipelineSchedule::where('repository_id', $repository->id)->orderBy('next_at')->get()->map(fn (PipelineSchedule $schedule) => [
                'cron' => $schedule->cron,
                'timezone' => $schedule->timezone,
                'branch' => $schedule->branch ?? $repository->default_branch,
                'next_at' => $schedule->next_at->timestamp,
            ]),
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

        $data = $request->validate(['branch' => ['required', 'string', 'max:255']]);
        $run = $trigger->byHand($repository, $request->user(), $data['branch']);

        return to_route('pipelines.show', [$project, $repository, $run->number]);
    }

    public function show(Request $request, Project $project, Repository $repository, int $number): Response
    {
        $role = $this->projectRole($request, $project);
        $run = $repository->pipelineRun($number);
        $config = $run->config === null ? null : PipelineConfig::fromArray($run->config);

        return Inertia::render('pipelines/show', RepositoryController::shared($project, $repository, $role) + [
            'run' => $this->summary($run) + [
                'error' => $run->error,
                'warnings' => $run->warnings ?? [],
                'tests' => $run->load(['jobs' => fn ($jobs) => $jobs->with(PipelineRun::STEPS_WITHOUT_LOGS)])->tests(),
                'notes' => $run->notes()->with('step:id,name')->get()->map(fn (PipelineNote $note) => $note->shown()),
                'artifacts' => $run->artifacts->map(fn (PipelineArtifact $artifact) => [
                    'id' => $artifact->id,
                    'name' => $artifact->name,
                    // Which PHP version left it, when there is more than one
                    'php' => count($config?->php ?? []) > 1 ? $artifact->php : null,
                    'file' => $artifact->file,
                    'size' => $artifact->size,
                    'expires_at' => $artifact->expires_at->timestamp,
                ]),
                'services' => $config?->services ?? [],
                'secrets' => $config?->secrets ?? [],
                'deployments' => Deployment::where('repository_id', $repository->id)->where('commit_sha', $run->commit_sha)->with(DeploymentView::WITH)->select(DeploymentView::COLUMNS)->oldest('id')->get()->map(DeploymentView::summary(...)),
                'stalled' => $run->status === PipelineStatus::Queued && $run->created_at->lt(now()->subSeconds(30)),
                'jobs' => $run->jobs->map(fn (PipelineJob $job) => [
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
                        'tests' => $step->tests,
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
        $run = $repository->pipelineRun($number);
        $step = $run->step($step);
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

    public function artifact(Request $request, Project $project, Repository $repository, int $number, int $artifact): BinaryFileResponse
    {
        $this->projectRole($request, $project);

        return $repository->pipelineRun($number)->artifacts()->findOrFail($artifact)->download();
    }

    public function cancel(Request $request, Project $project, Repository $repository, int $number): RedirectResponse
    {
        $this->projectRole($request, $project, 'write');
        $repository->pipelineRun($number)->cancel();

        return back();
    }

    public function rerun(Request $request, Project $project, Repository $repository, int $number, PipelineTrigger $trigger): RedirectResponse
    {
        $this->projectRole($request, $project, 'write');

        $again = $trigger->again($repository->pipelineRun($number), $request->user());

        return to_route('pipelines.show', [$project, $repository, $again->number]);
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(PipelineRun $run): array
    {
        return [
            'number' => $run->number,
            'status' => $run->status->value,
            'canceling' => $run->isCanceling(),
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
