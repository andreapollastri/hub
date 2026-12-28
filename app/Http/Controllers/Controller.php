<?php

namespace App\Http\Controllers;

use App\Enums\ProjectRole;
use App\Models\Project;
use Illuminate\Http\Request;

abstract class Controller
{
    /**
     * The signed-in user's role in a project.
     *
     * People who are not members get a 404, so a project's existence is not
     * revealed. Members without enough rights get a 403.
     *
     * @param  'view'|'write'|'manage'  $ability
     */
    protected function projectRole(Request $request, Project $project, string $ability = 'view'): ProjectRole
    {
        $role = $project->roleOf($request->user());

        abort_if($role === null, 404);
        abort_if($ability === 'write' && ! $role->canWrite(), 403);
        abort_if($ability === 'manage' && ! $role->canManage(), 403);

        return $role;
    }

    /**
     * Whether the signed-in user looks after a project: its members, its
     * name, its rules. Its owners do, and the administrators of the server,
     * who are not members for that and do not read its code.
     */
    protected function ownsProject(Request $request, Project $project): ?ProjectRole
    {
        $role = $project->roleOf($request->user());

        if ($role !== ProjectRole::Owner && ! $request->user()->isAdmin()) {
            abort($role === null ? 404 : 403);
        }

        return $role;
    }
}
