<?php

namespace App\Http\Controllers;

use App\Enums\AuditAction;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Models\Invitation;
use App\Models\SsoProvider;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\People\Invitations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The page of an invitation link, for somebody who has no account yet. Who
 * is signed in already accepts with the account they have.
 */
class InvitationController extends Controller
{
    public function show(Request $request, string $token): Response
    {
        $invitation = Invitation::findUsable($token)?->load(['projects', 'inviter:id,name']);

        return Inertia::render('auth/invitation', [
            'token' => $token,
            'invitation' => $invitation === null ? null : [
                'email' => $invitation->email,
                'name' => $invitation->name,
                'by' => $invitation->inviter?->name,
                'projects' => $invitation->projects->pluck('name'),
            ],
            'signed_in_as' => $request->user()?->email,
            'providers' => SsoProvider::buttons(),
            'passwords' => ! SsoProvider::isTheOnlyWayIn(),
        ]);
    }

    public function accept(Request $request, string $token, Invitations $invitations, AuditLog $audit): RedirectResponse
    {
        $invitation = Invitation::findUsable($token) ?? throw ValidationException::withMessages(['name' => 'This invitation has expired, or was used already. Ask for a new one.']);

        if ($request->user() !== null) {
            $invitations->accept($invitation, $request->user());

            return to_route('projects.index');
        }

        if (SsoProvider::isTheOnlyWayIn()) {
            throw ValidationException::withMessages(['name' => 'On this Hub people sign in with the account of their organisation.']);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        if (User::where('email', $invitation->email)->exists()) {
            throw ValidationException::withMessages(['name' => 'There is an account with this address already: sign in, then open the link again.']);
        }

        $user = DB::transaction(function () use ($invitation, $data, $invitations) {
            $user = User::create(['name' => $data['name'], 'email' => $invitation->email, 'password' => $data['password']]);
            $user->forceFill(['email_verified_at' => now()])->save();
            $invitations->accept($invitation, $user);

            return $user;
        });
        $audit->record(AuditAction::Registered, $user, subject: 'With an invitation');

        return AuthenticatedSessionController::enter($request, $user, false, 'Invitation');
    }
}
