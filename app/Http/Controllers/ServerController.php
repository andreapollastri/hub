<?php

namespace App\Http\Controllers;

use App\Models\Server;
use App\Services\Deployments\Cipi;
use App\Services\Deployments\Servers;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The servers with Cipi that Hub deploys to, for administrators.
 */
class ServerController extends Controller
{
    public function __construct(private readonly Servers $servers) {}

    public function index(): Response
    {
        return Inertia::render('server/servers', [
            'servers' => Server::with('projects:id,name')->orderBy('name')->get()->map(self::present(...)),
            'projects' => Servers::projects(),
            'abilities' => Cipi::ABILITIES,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function present(Server $server): array
    {
        return [
            'id' => $server->id,
            'name' => $server->name,
            'url' => $server->url,
            'version' => $server->version,
            'error' => $server->error,
            'tells' => $server->tells,
            'checked_at' => $server->checked_at?->getTimestamp(),
            'heard_at' => $server->heard_at?->getTimestamp(),
            'all_projects' => $server->all_projects,
            'projects' => $server->projects->map->only('id', 'name')->values(),
            'environments' => Servers::environments($server),
        ];
    }

    public function store(Request $request): RedirectResponse
    {
        $this->servers->save(null, $request->only('name', 'url', 'token', 'all_projects', 'projects'), $request->user());

        return back();
    }

    public function update(Request $request, Server $server): RedirectResponse
    {
        $this->servers->save($server, $request->only('url', 'token', 'all_projects', 'projects'), $request->user());

        return back();
    }

    public function check(Request $request, Server $server): RedirectResponse
    {
        $this->servers->check($server, $request->user());

        return back();
    }

    public function destroy(Request $request, Server $server): RedirectResponse
    {
        $this->servers->remove($server, $request->user());

        return back();
    }
}
