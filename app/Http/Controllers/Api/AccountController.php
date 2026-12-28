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
            'name' => $request->user()->name,
            'email' => $request->user()->email,
            'pipelines' => (bool) config('hub.pipelines.enabled'),
        ]]);
    }
}
