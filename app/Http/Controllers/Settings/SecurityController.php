<?php

namespace App\Http\Controllers\Settings;

use App\Enums\AuditAction;
use App\Http\Controllers\Controller;
use App\Models\SsoIdentity;
use App\Models\SsoProvider;
use App\Services\Audit\AuditLog;
use App\Services\Security\Sessions;
use App\Services\Security\TwoFactor;
use App\Services\Sso\SsoProviders;
use App\Services\Sso\SsoSession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Passkeys\Passkey;

/**
 * How a person signs in: the second factor, the passkeys and the browsers
 * they are signed in with. Its routes ask for the password again when it was
 * last typed long ago.
 */
class SecurityController extends Controller
{
    public function show(Request $request, TwoFactor $twoFactor, Sessions $sessions): Response
    {
        $user = $request->user();
        $pending = $user->hasTwoFactor() ? null : $twoFactor->key($user);

        return Inertia::render('settings/security', [
            'two_factor' => [
                'enabled' => $user->hasTwoFactor(),
                'recovery_codes_left' => count($user->two_factor_recovery_codes ?? []),
                // Only while the app is being set up: afterwards the key is never shown again
                'setup' => $pending === null ? null : ['qr' => $twoFactor->qrCode($user), 'key' => $pending],
            ],
            // Shown once: only their hashes are stored
            'recovery_codes' => $request->session()->get('recovery_codes'),
            'passkeys' => $user->passkeys()->latest()->get()->map(fn (Passkey $passkey) => [
                'id' => $passkey->id,
                'name' => $passkey->name,
                'authenticator' => $passkey->authenticator,
                'created_at' => $passkey->created_at?->timestamp,
                'last_used_at' => $passkey->last_used_at?->timestamp,
            ]),
            'sign_on' => ['identities' => SsoProviders::of($user), 'providers' => SsoProvider::buttons()],
            'sessions' => $sessions->of($user, $request),
            'required' => (bool) config('hub.require_two_factor') && ! $user->hasStrongSignIn() && ! SsoSession::answersForTheSecondFactor($request),
        ]);
    }

    public function untie(Request $request, SsoIdentity $identity, SsoProviders $providers): RedirectResponse
    {
        abort_unless($identity->user_id === $request->user()->id, 404);
        $providers->untie($identity, $request->user());

        return back();
    }

    /** A key for the authenticator app. It counts from the moment a code of the app is confirmed. */
    public function startTwoFactor(Request $request, TwoFactor $twoFactor): RedirectResponse
    {
        abort_if($request->user()->hasTwoFactor(), 409, 'Two-factor authentication is on already.');

        $twoFactor->start($request->user());

        return back();
    }

    public function confirmTwoFactor(Request $request, TwoFactor $twoFactor): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:20']]);
        $codes = $twoFactor->confirm($request->user(), $data['code'])
            ?? throw ValidationException::withMessages(['code' => 'This is not the code the app shows now. If it keeps happening, check the clock of your phone.']);

        return back()->with('recovery_codes', $codes);
    }

    public function renewRecoveryCodes(Request $request, TwoFactor $twoFactor): RedirectResponse
    {
        abort_unless($request->user()->hasTwoFactor(), 404);

        return back()->with('recovery_codes', $twoFactor->renewRecoveryCodes($request->user()));
    }

    public function disableTwoFactor(Request $request, TwoFactor $twoFactor): RedirectResponse
    {
        $twoFactor->disable($request->user());

        return back();
    }

    public function endOtherSessions(Request $request, Sessions $sessions, AuditLog $audit): RedirectResponse
    {
        $sessions->endOthers($request->user(), $request);
        $audit->record(AuditAction::SessionsEnded, $request->user());

        return back();
    }
}
