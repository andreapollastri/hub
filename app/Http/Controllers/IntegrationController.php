<?php

namespace App\Http\Controllers;

use App\Http\Requests\DeployTokenRequest;
use App\Http\Requests\WebhookRequest;
use App\Models\DeployToken;
use App\Models\Project;
use App\Models\Repository;
use App\Models\Webhook;
use App\Services\Mirrors\GitMirrors;
use App\Services\Webhooks\WebhookSender;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * What connects a repository to the rest: the deploy tokens that let a
 * server read it, the webhooks Hub calls when it changes, and its copy on
 * GitHub. Owners and maintainers only.
 */
class IntegrationController extends Controller
{
    public function index(Request $request, Project $project, Repository $repository): Response
    {
        $role = $this->projectRole($request, $project, 'manage');

        return Inertia::render('repositories/integrations', RepositoryController::shared($project, $repository, $role) + [
            'deploy_tokens' => $repository->deployTokens()->with('createdBy:id,name')->latest('id')->get()->map(fn (DeployToken $token) => [
                'id' => $token->id,
                'name' => $token->name,
                'packages' => $token->packages,
                'created_at' => $token->created_at->timestamp,
                'created_by' => $token->createdBy?->name,
                'last_used_at' => $token->last_used_at?->timestamp,
            ]),
            'webhooks' => $repository->webhooks()->with('createdBy:id,name')->latest('id')->get()->map(fn (Webhook $webhook) => [
                'id' => $webhook->id,
                'url' => $webhook->url,
                'branch' => $webhook->branch,
                'events' => $webhook->events,
                'created_at' => $webhook->created_at->timestamp,
                'created_by' => $webhook->createdBy?->name,
                'delivered_at' => $webhook->delivered_at?->timestamp,
                'delivered' => $webhook->delivered(),
                'status' => $webhook->status,
                'error' => $webhook->error,
            ]),
            'mirror' => ($mirror = $repository->mirror()->with('createdBy:id,name')->first()) === null ? null : GitMirrors::present($mirror),
            // Shown once, right after creation. Only the hash is stored.
            'new_deploy_token' => $request->session()->get('new_deploy_token'),
        ]);
    }

    public function storeDeployToken(DeployTokenRequest $request, Project $project, Repository $repository): RedirectResponse
    {
        [, $plain] = DeployToken::issue($repository, $request->user(), $request->validated('name'), (bool) $request->validated('packages', true));

        return to_route('integrations.index', [$project, $repository])->with('new_deploy_token', $plain);
    }

    public function destroyDeployToken(Request $request, Project $project, Repository $repository, int $token): RedirectResponse
    {
        $this->projectRole($request, $project, 'manage');

        $repository->deployTokens()->findOrFail($token)->revoke($request->user());

        return to_route('integrations.index', [$project, $repository]);
    }

    public function storeWebhook(WebhookRequest $request, Project $project, Repository $repository): RedirectResponse
    {
        Webhook::add($repository, $request->user(), $request->validated());

        return to_route('integrations.index', [$project, $repository]);
    }

    public function destroyWebhook(Request $request, Project $project, Repository $repository, int $webhook): RedirectResponse
    {
        $this->projectRole($request, $project, 'manage');

        $repository->webhooks()->findOrFail($webhook)->remove($request->user());

        return to_route('integrations.index', [$project, $repository]);
    }

    /**
     * Call a webhook now, to see whether it answers.
     */
    public function pingWebhook(Request $request, Project $project, Repository $repository, int $webhook, WebhookSender $sender): RedirectResponse
    {
        $this->projectRole($request, $project, 'manage');

        $sender->ping($repository->webhooks()->whereKey($webhook)->firstOrFail());

        return to_route('integrations.index', [$project, $repository]);
    }

    /** Start a copy on GitHub, or change where it is and what it holds. */
    public function saveMirror(Request $request, Project $project, Repository $repository, GitMirrors $mirrors): RedirectResponse
    {
        $this->projectRole($request, $project, 'manage');
        $mirrors->save($repository, $request->only('url', 'token', 'branches', 'tags'), $request->user());

        return to_route('integrations.index', [$project, $repository]);
    }

    /** Do it now, and with "overwrite" also where somebody else pushed. */
    public function syncMirror(Request $request, Project $project, Repository $repository, GitMirrors $mirrors): RedirectResponse
    {
        $this->projectRole($request, $project, 'manage');
        $mirror = $repository->mirror()->firstOrFail();
        $request->boolean('overwrite') ? $mirrors->overwrite($mirror, $request->user()) : $mirrors->ask($mirror);

        return to_route('integrations.index', [$project, $repository]);
    }

    public function destroyMirror(Request $request, Project $project, Repository $repository, GitMirrors $mirrors): RedirectResponse
    {
        $this->projectRole($request, $project, 'manage');
        $mirrors->remove($repository->mirror()->firstOrFail(), $request->user());

        return to_route('integrations.index', [$project, $repository]);
    }
}
