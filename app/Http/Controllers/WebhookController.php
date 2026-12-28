<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Repository;
use App\Models\Webhook;
use App\Services\Webhooks\WebhookDispatcher;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The webhooks of a repository, for its owners and maintainers: the same
 * ones the API manages.
 */
class WebhookController extends Controller
{
    public function index(Request $request, Project $project, Repository $repository): Response
    {
        $role = $this->projectRole($request, $project, 'manage');

        return Inertia::render('repositories/webhooks', RepositoryController::shared($project, $repository, $role) + [
            'webhooks' => $repository->webhooks()->with('createdBy:id,name')->orderBy('id')->get()->map(fn (Webhook $webhook) => [
                'id' => $webhook->id,
                'url' => $webhook->url,
                'branch' => $webhook->branch,
                'created_at' => $webhook->created_at->timestamp,
                'created_by' => $webhook->createdBy?->name,
                'last_delivered_at' => $webhook->last_delivered_at?->timestamp,
                'last_status' => $webhook->last_status,
                'last_error' => $webhook->last_error,
            ]),
        ]);
    }

    public function store(Request $request, Project $project, Repository $repository): RedirectResponse
    {
        $this->projectRole($request, $project, 'manage');

        Webhook::register($repository, $request->user(), $request->only('url', 'secret', 'branch'));

        return back();
    }

    /** Send a test request now: the list then says how it went. */
    public function ping(Request $request, Project $project, Repository $repository, int $webhook, WebhookDispatcher $webhooks): RedirectResponse
    {
        $this->projectRole($request, $project, 'manage');

        $webhooks->ping($repository->webhooks()->findOrFail($webhook));

        return back();
    }

    public function destroy(Request $request, Project $project, Repository $repository, int $webhook): RedirectResponse
    {
        $this->projectRole($request, $project, 'manage');

        $repository->webhooks()->findOrFail($webhook)->remove($request->user());

        return back();
    }
}
