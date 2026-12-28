<?php

namespace App\Http\Controllers\Api;

use App\Models\Project;
use App\Models\Secret;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The secrets of a project. The value goes in and never comes out.
 */
class SecretController extends Controller
{
    public function index(Request $request, Project $project): JsonResponse
    {
        $this->projectRole($request, $project, 'manage');

        return $this->data($project->secrets()->with('updatedBy:id,name')->orderBy('name')->get()->map(self::secret(...)));
    }

    /** Add it, or give it a new value. */
    public function update(Request $request, Project $project, string $name): JsonResponse
    {
        $this->projectRole($request, $project, 'manage');

        return $this->data(self::secret(Secret::put($project, ['name' => $name] + $request->only('value'), $request->user())));
    }

    public function destroy(Request $request, Project $project, string $name): Response
    {
        $this->projectRole($request, $project, 'manage');
        $project->secrets()->where('name', $name)->firstOrFail()->forget($request->user());

        return response()->noContent();
    }

    /** @return array<string, mixed> */
    private static function secret(Secret $secret): array
    {
        return ['name' => $secret->name, 'updated_by' => $secret->updatedBy?->name, 'updated_at' => $secret->updated_at?->timestamp];
    }
}
