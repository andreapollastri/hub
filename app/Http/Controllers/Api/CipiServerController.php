<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\ServerController as Pages;
use App\Models\Project;
use App\Models\Server;
use App\Services\Deployments\Servers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/** The servers with Cipi that Hub deploys to, for administrators. The token goes in and never comes out. */
class CipiServerController extends Controller
{
    public function __construct(private readonly Servers $servers) {}

    public function index(): JsonResponse
    {
        return $this->data(Server::with('projects:id,name,slug')->orderBy('name')->get()->map(self::server(...)));
    }

    public function show(Server $server): JsonResponse
    {
        return $this->data(self::server($server));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->show($this->servers->save(null, $request->only('name') + $this->input($request, null), $request->user())->refresh())->setStatusCode(201);
    }

    public function update(Request $request, Server $server): JsonResponse
    {
        $this->servers->save($server, $this->input($request, $server), $request->user());

        return $this->show($server->refresh());
    }

    /** Ask it again whether it is there. */
    public function check(Request $request, Server $server): JsonResponse
    {
        $this->servers->check($server, $request->user());

        return $this->show($server->refresh());
    }

    public function destroy(Request $request, Server $server): Response
    {
        $this->servers->remove($server, $request->user());

        return response()->noContent();
    }

    /**
     * What is not named stays as it is. The projects come by their slug.
     *
     * @return array<string, mixed>
     */
    private function input(Request $request, ?Server $server): array
    {
        $input = $request->only('url', 'token', 'all_projects') + ($server === null ? [] : ['url' => $server->url, 'all_projects' => $server->all_projects]);
        $slugs = $request->validate(['projects' => ['array', 'max:500'], 'projects.*' => ['string']])['projects'] ?? null;

        if ($slugs === null) {
            return $input + ['projects' => $server?->projects()->pluck('projects.id')->all() ?? []];
        }

        $ids = Project::whereIn('slug', $slugs)->pluck('id', 'slug');

        if ($unknown = array_diff($slugs, $ids->keys()->all())) {
            throw ValidationException::withMessages(['projects' => 'There is no project '.implode(', ', $unknown).'.']);
        }

        return $input + ['projects' => $ids->values()->all()];
    }

    /** @return array<string, mixed> */
    private static function server(Server $server): array
    {
        return ['projects' => $server->projects()->orderBy('slug')->pluck('slug')->all()] + Pages::present($server);
    }
}
