<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\DeployTokenRequest;
use App\Models\DeployToken;
use App\Models\Project;
use App\Models\Repository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class DeployTokenController extends Controller
{
    public function index(Request $request, Project $project, Repository $repository): JsonResponse
    {
        $this->projectRole($request, $project, 'manage');

        return response()->json(['data' => $repository->deployTokens()->with('createdBy:id,name')->orderBy('id')->get()->map($this->token(...))]);
    }

    /**
     * The only answer that carries the token itself.
     */
    public function store(DeployTokenRequest $request, Project $project, Repository $repository): JsonResponse
    {
        [$token, $plain] = DeployToken::issue($repository, $request->user(), $request->validated('name'), (bool) $request->validated('packages', true));

        return response()->json(['data' => $this->token($token) + ['token' => $plain]], 201);
    }

    public function destroy(Request $request, Project $project, Repository $repository, int $token): Response
    {
        $this->projectRole($request, $project, 'manage');

        $repository->deployTokens()->findOrFail($token)->revoke($request->user());

        return response()->noContent();
    }

    /**
     * @return array<string, mixed>
     */
    private function token(DeployToken $token): array
    {
        return [
            'id' => $token->id,
            'name' => $token->name,
            'packages' => $token->packages,
            'created_by' => $token->createdBy?->name,
            'created_at' => $token->created_at->toIso8601ZuluString(),
            'last_used_at' => $token->last_used_at?->toIso8601ZuluString(),
        ];
    }
}
