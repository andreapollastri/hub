<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\PipelineResource;
use App\Models\PipelineRun;
use App\Models\Project;
use App\Models\Repository;
use App\Services\Pipelines\PipelineTrigger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

class PipelineController extends Controller
{
    public function index(Request $request, Project $project, Repository $repository): AnonymousResourceCollection
    {
        $this->projectRole($request, $project);

        $data = $request->validate(['ref' => ['nullable', 'string', 'max:255']]);

        return PipelineResource::collection($repository->pipelineRuns()->chaperone('repository')
            ->with('user:id,name')
            ->when($data['ref'] ?? null, fn ($runs, string $ref) => $runs->where('ref', $ref))
            ->latest('number')
            ->simplePaginate($this->perPage($request))->withQueryString());
    }

    /** Run the pipeline of a branch. */
    public function store(Request $request, Project $project, Repository $repository, PipelineTrigger $trigger): JsonResponse
    {
        $this->projectRole($request, $project, 'write');

        $data = $request->validate(['branch' => ['required', 'string', 'max:255']]);

        return $this->started($trigger->byHand($repository, $request->user(), $data['branch']));
    }

    public function show(Request $request, Project $project, Repository $repository, int $number): PipelineResource
    {
        $this->projectRole($request, $project);

        return new PipelineResource($repository->pipelineRun($number)->load(['jobs' => fn ($jobs) => $jobs->with(PipelineRun::STEPS_WITHOUT_LOGS), 'artifacts', 'notes.step:id,name']));
    }

    /** What a step printed, as it is. */
    public function log(Request $request, Project $project, Repository $repository, int $number, int $step): Response
    {
        $this->projectRole($request, $project);

        return response((string) $repository->pipelineRun($number)->step($step)->log, 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function artifact(Request $request, Project $project, Repository $repository, int $number, int $artifact): BinaryFileResponse
    {
        $this->projectRole($request, $project);

        return $repository->pipelineRun($number)->artifacts()->findOrFail($artifact)->download();
    }

    public function cancel(Request $request, Project $project, Repository $repository, int $number): PipelineResource
    {
        $this->projectRole($request, $project, 'write');

        $run = $repository->pipelineRun($number);
        $run->cancel();

        return new PipelineResource($repository->pipelineRun($number));
    }

    /** The same commit again, as a new run. */
    public function rerun(Request $request, Project $project, Repository $repository, int $number, PipelineTrigger $trigger): JsonResponse
    {
        $this->projectRole($request, $project, 'write');

        return $this->started($trigger->again($repository->pipelineRun($number), $request->user()));
    }

    private function started(PipelineRun $run): JsonResponse
    {
        return PipelineResource::make($run->load('user:id,name'))->response()->setStatusCode(201);
    }
}
