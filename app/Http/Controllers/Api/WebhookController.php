<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\WebhookResource;
use App\Models\Project;
use App\Models\Repository;
use App\Models\Webhook;
use App\Services\Webhooks\WebhookDispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class WebhookController extends Controller
{
    public function index(Request $request, Project $project, Repository $repository): AnonymousResourceCollection
    {
        $this->projectRole($request, $project, 'manage');

        return WebhookResource::collection($repository->webhooks()->orderBy('id')->get());
    }

    public function store(Request $request, Project $project, Repository $repository): JsonResponse
    {
        $this->projectRole($request, $project, 'manage');

        $webhook = Webhook::register($repository, $request->user(), $request->only('url', 'secret', 'branch'));

        return WebhookResource::make($webhook)->response()->setStatusCode(201);
    }

    public function destroy(Request $request, Project $project, Repository $repository, int $webhook): Response
    {
        $this->projectRole($request, $project, 'manage');

        $repository->webhooks()->findOrFail($webhook)->remove($request->user());

        return response()->noContent();
    }

    /** Send a test request now, and say how it went. */
    public function ping(Request $request, Project $project, Repository $repository, int $webhook, WebhookDispatcher $webhooks): WebhookResource
    {
        $this->projectRole($request, $project, 'manage');

        return new WebhookResource($webhooks->ping($repository->webhooks()->findOrFail($webhook)));
    }
}
