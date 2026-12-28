<?php

namespace App\Http\Controllers\Settings;

use App\Enums\AuditAction;
use App\Enums\TokenAccess;
use App\Http\Controllers\Controller;
use App\Models\AccessToken;
use App\Models\Project;
use App\Services\Audit\AuditLog;
use App\Services\Packages\Policy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AccessTokenController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('settings/tokens', [
            'tokens' => $request->user()->accessTokens()->with('project:id,name')->latest()->get()->map(fn (AccessToken $token) => [
                'id' => $token->id,
                'name' => $token->name,
                'access' => $token->access->label(),
                'project' => $token->project?->name,
                'packages' => $token->packages,
                'created_at' => $token->created_at->timestamp,
                'last_used_at' => $token->last_used_at?->timestamp,
                'expires_at' => $token->expires_at?->timestamp,
                'expired' => $token->expires_at?->isPast() ?? false,
            ]),
            'access' => TokenAccess::options(),
            'projects' => $request->user()->projects()->orderBy('name')->get()->map(fn (Project $project) => ['id' => $project->id, 'name' => $project->name]),
        ]);
    }

    public function store(Request $request, AuditLog $audit): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'expires_in' => ['nullable', Rule::in([7, 30, 90, 365])],
            'access' => ['required', Rule::enum(TokenAccess::class)],
            'project' => ['nullable', 'integer'],
            'packages' => ['nullable', 'array', 'max:50'],
            'packages.*' => ['string', 'max:214', 'regex:'.Policy::PATTERN],
        ], ['packages.*.regex' => 'Write names such as acme/shop-sdk, acme/* or @acme/*.']);

        $access = TokenAccess::from($data['access']);
        $project = isset($data['project']) ? $request->user()->projects()->find($data['project']) ?? throw ValidationException::withMessages(['project' => 'You are not in this project.']) : null;

        $days = (int) ($data['expires_in'] ?? 0);
        [$token, $plain] = AccessToken::issue($request->user(), $data['name'], $days > 0 ? now()->addDays($days) : null, $access,
            $project, $access === TokenAccess::Packages ? array_values(array_unique($data['packages'] ?? [])) : null);
        $audit->record(AuditAction::TokenCreated, $request->user(), subject: $token->name.' ('.$token->access->label().($project === null ? '' : ', '.$project->name).($token->packages === null ? '' : ', '.implode(' ', $token->packages)).')');

        // Back to the page it was asked from: the settings, or the Clone dialog of a repository.
        // HandleInertiaRequests shows it there, once: only the hash is stored.
        return back(fallback: route('tokens.index'))->with('new_token', $plain);
    }

    public function destroy(Request $request, AccessToken $token, AuditLog $audit): RedirectResponse
    {
        abort_unless($token->user_id === $request->user()->id, 404);

        $token->delete();
        $audit->record(AuditAction::TokenRevoked, $request->user(), subject: $token->name);

        return to_route('tokens.index');
    }
}
