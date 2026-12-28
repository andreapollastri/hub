<?php

namespace App\Http\Middleware;

use App\Models\Project;
use App\Models\Repository;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * An address from before a project or a repository was renamed, or moved.
 * The browser is sent to the one of now; the API and a form that was open
 * meanwhile are answered as if they had it.
 */
class CurrentAddress
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $project = $route?->parameter('project');
        $repository = $route?->parameter('repository');

        if (! $project instanceof Project) {
            return $next($request);
        }

        if ($repository instanceof Repository && $repository->project_id !== $project->id) {
            $project = $repository->project;
            $route->setParameter('project', $project);
        }

        $asked = [$route->originalParameter('project'), $repository instanceof Repository ? $route->originalParameter('repository') : null];
        $now = [$project->slug, $repository instanceof Repository ? $repository->slug : null];

        if ($asked !== $now && $request->isMethodSafe() && ! $request->is('api/*')) {
            // The new name is for whoever may see the project
            abort_unless($project->roleOf($request->user()) !== null || $request->user()?->isAdmin(), 404);

            $old = '/projects/'.implode('/', array_map('rawurlencode', array_filter($asked, is_string(...))));
            $rest = substr($request->getPathInfo(), strlen($old));

            return redirect('/projects/'.implode('/', array_filter($now)).$rest.($request->getQueryString() === null ? '' : '?'.$request->getQueryString()));
        }

        return $next($request);
    }
}
