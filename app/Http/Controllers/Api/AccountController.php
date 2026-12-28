<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Who the token belongs to, and what this Hub can do. */
class AccountController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        return response()->json(['data' => [
            'id' => $request->user()->id,
            'name' => $request->user()->name,
            'email' => $request->user()->email,
            // With this token: one for everyday work administers nothing
            'administrator' => $request->user()->isAdmin(),
            // The one project the token opens, when it does not open them all
            'project' => $request->user()->onlyProject === null ? null : $request->user()->projects()->value('slug'),
            'pipelines' => (bool) config('hub.pipelines.enabled'),
        ]]);
    }
}
