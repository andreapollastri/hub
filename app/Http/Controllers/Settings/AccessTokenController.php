<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\AccessToken;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class AccessTokenController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('settings/tokens', [
            'tokens' => $request->user()->accessTokens()->latest()->get()->map(fn (AccessToken $token) => [
                'id' => $token->id,
                'name' => $token->name,
                'api' => $token->api,
                'created_at' => $token->created_at->timestamp,
                'last_used_at' => $token->last_used_at?->timestamp,
                'expires_at' => $token->expires_at?->timestamp,
                'expired' => $token->expires_at?->isPast() ?? false,
            ]),
            // Shown once, right after creation. Only the hash is stored.
            'new_token' => $request->session()->get('new_token'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'expires_in' => ['nullable', Rule::in([7, 30, 90, 365])],
            'api' => ['boolean'],
        ]);

        $days = (int) ($data['expires_in'] ?? 0);
        [, $plain] = AccessToken::issue($request->user(), $data['name'], $days > 0 ? now()->addDays($days) : null, $request->boolean('api'));

        return to_route('tokens.index')->with('new_token', $plain);
    }

    public function destroy(Request $request, AccessToken $token): RedirectResponse
    {
        abort_unless($token->user_id === $request->user()->id, 404);

        $token->delete();

        return to_route('tokens.index');
    }
}
