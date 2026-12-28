<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\WebhookRequest;
use App\Models\Project;
use App\Models\Repository;
use App\Models\Webhook;
use App\Services\Webhooks\WebhookSender;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The webhooks of a repository. The secret goes in and never comes out.
 */
class WebhookController extends Controller
{
    public function index(Request $request, Project $project, Repository $repository): JsonResponse
    {
        $this->projectRole($request, $project, 'manage');

        return response()->json(['data' => $repository->webhooks()->with('createdBy:id,name')->orderBy('id')->get()->map($this->webhook(...))]);
    }

    public function store(WebhookRequest $request, Project $project, Repository $repository): JsonResponse
    {
        return response()->json(['data' => $this->webhook(Webhook::add($repository, $request->user(), $request->validated()))], 201);
    }

    public function destroy(Request $request, Project $project, Repository $repository, int $webhook): Response
    {
        $this->projectRole($request, $project, 'manage');

        $repository->webhooks()->findOrFail($webhook)->remove($request->user());

        return response()->noContent();
    }

    /**
     * Call the webhook now and say how it went.
     */
    public function ping(Request $request, Project $project, Repository $repository, int $webhook, WebhookSender $sender): JsonResponse
    {
        $this->projectRole($request, $project, 'manage');

        $model = $repository->webhooks()->whereKey($webhook)->firstOrFail();
        $sender->ping($model);

        return response()->json(['data' => $this->webhook($model->refresh())]);
    }

    /**
     * @return array<string, mixed>
     */
    private function webhook(Webhook $webhook): array
    {
        return [
            'id' => $webhook->id,
            'url' => $webhook->url,
            // Null for every branch and tag.
            'branch' => $webhook->branch,
            'events' => $webhook->events,
            'created_by' => $webhook->createdBy?->name,
            'created_at' => $webhook->created_at->toIso8601ZuluString(),
            // The last call: null when there was none yet.
            'delivered' => $webhook->delivered(),
            'delivered_at' => $webhook->delivered_at?->toIso8601ZuluString(),
            'status' => $webhook->status,
            'error' => $webhook->error,
        ];
    }
}
