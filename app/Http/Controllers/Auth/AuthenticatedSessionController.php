<?php

namespace App\Http\Controllers\Auth;

use App\Enums\AuditAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\People\PeopleSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;

class AuthenticatedSessionController extends Controller
{
    /**
     * Show the login page.
     */
    public function create(Request $request): Response
    {
        return Inertia::render('auth/login', [
            'canResetPassword' => Route::has('password.request'),
            'canRegister' => PeopleSettings::current()->registration,
            'status' => $request->session()->get('status'),
        ]);
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse
    {
        $user = $request->authenticate();

        return $user->hasTwoFactor()
            ? TwoFactorChallengeController::ask($request, $user, $request->boolean('remember'))
            : self::enter($request, $user, $request->boolean('remember'), 'Password');
    }

    /** Sign in somebody who has proved who they are. */
    public static function enter(Request $request, User $user, bool $remember, string $how): RedirectResponse
    {
        Auth::login($user, $remember);
        $request->session()->regenerate();
        // They typed the password a moment ago: the pages that ask for it again can wait.
        $request->session()->passwordConfirmed();
        app(AuditLog::class)->record(AuditAction::SignedIn, $user, subject: $how);

        return redirect()->intended(route('dashboard', absolute: false));
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        app(AuditLog::class)->record(AuditAction::SignedOut, $request->user());
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }
}
