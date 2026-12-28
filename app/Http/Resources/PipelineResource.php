<?php

namespace App\Http\Resources;

use App\Models\PipelineJob;
use App\Models\PipelineRun;
use App\Models\PipelineStep;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A run of a pipeline, with its jobs and their steps when they were loaded.
 *
 * @mixin PipelineRun
 */
class PipelineResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'number' => $this->number,
            'status' => $this->status->value,
            'canceling' => $this->isCanceling(),
            'trigger' => $this->trigger,
            'ref' => $this->ref,
            'ref_type' => $this->ref_type,
            'commit' => $this->commit_sha,
            'subject' => $this->commit_subject,
            'author' => $this->commit_author,
            'started_by' => $this->user?->name,
            'error' => $this->error,
            'duration' => $this->duration(),
            'html_url' => $this->repository->htmlUrl().'/pipelines/'.$this->number,
            'created_at' => $this->created_at->toIso8601ZuluString(),
            'finished_at' => $this->finished_at?->toIso8601ZuluString(),
            'jobs' => $this->whenLoaded('jobs', fn () => $this->jobs->map(fn (PipelineJob $job) => [
                'stage' => $job->stage,
                'php' => $job->php,
                'status' => $job->status->value,
                'steps' => $job->steps->map(fn (PipelineStep $step) => [
                    'id' => $step->id,
                    'name' => $step->name,
                    'command' => $step->command,
                    'status' => $step->status->value,
                    'exit_code' => $step->exit_code,
                ]),
            ])),
        ];
    }
}
