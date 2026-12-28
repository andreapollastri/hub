<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Whose token this is, and the projects it reaches.
 */
class AccountController extends Controller
{
    public function user(Request $request): JsonResponse
    {
        return response()->json(['data' => ['name' => $request->user()->name, 'email' => $request->user()->email]]);
    }

    public function projects(Request $request): JsonResponse
    {
        $projects = $request->user()->projects()->withCount('repositories')->orderBy('name')->get();

        return response()->json(['data' => $projects->map(fn (Project $project) => [
            'slug' => $project->slug,
            'name' => $project->name,
            'description' => $project->description,
            'role' => $project->pivot->role,
            'repositories_count' => $project->repositories_count,
            'html_url' => url('/projects/'.$project->slug),
        ])]);
    }
}
