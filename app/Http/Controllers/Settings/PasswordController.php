<?php

namespace App\Http\Controllers\Settings;

use App\Enums\AuditAction;
use App\Http\Controllers\Controller;
use App\Models\SsoProvider;
use App\Services\Audit\AuditLog;
use App\Services\Security\Sessions;
use App\Support\Confirmed;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class PasswordController extends Controller
{
    /**
     * Show the user's password settings page.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('settings/password', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => $request->session()->get('status'),
            'has_password' => $request->user()->has_password,
            'passwords' => $request->user()->isAdmin() || ! SsoProvider::isTheOnlyWayIn(),
        ]);
    }

    /**
     * Update the user's password.
     */
    public function update(Request $request, Sessions $sessions, AuditLog $audit): RedirectResponse
    {
        // The first password of an account that a provider made
        if (! $request->user()->has_password && ! Confirmed::recently($request)) {
            return redirect()->guest(route('password.confirm'));
        }

        $validated = $request->validate([
            'current_password' => $request->user()->has_password ? ['required', 'current_password'] : [],
            'password' => ['required', Password::defaults(), 'confirmed'],
        ]);

        $request->user()->update([
            'password' => Hash::make($validated['password']),
        ]);

        // Whoever is signed in with the old password must not stay signed in
        $sessions->endOthers($request->user(), $request);
        $audit->record(AuditAction::PasswordChanged, $request->user());

        return back();
    }
}
