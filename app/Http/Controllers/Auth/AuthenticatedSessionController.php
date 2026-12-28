<?php

namespace App\Http\Controllers\Auth;

use App\Enums\AuditAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\SsoProvider;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\People\PeopleSettings;
use App\Services\Sso\SsoSession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class AuthenticatedSessionController extends Controller
{
    /**
     * Show the login page.
     */
    public function create(Request $request): Response
    {
        return Inertia::render('auth/login', [
            'canResetPassword' => Route::has('password.request'),
            'canRegister' => PeopleSettings::strangersCanRegister(),
            'providers' => SsoProvider::buttons(),
            // On a Hub with single sign-on only the form is for the administrators, who know where it is
            'passwords' => ! SsoProvider::isTheOnlyWayIn() || $request->boolean('local'),
            'status' => $request->session()->get('status'),
        ]);
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse
    {
        $user = $request->authenticate();
        SsoSession::forget($request);

        return $user->hasTwoFactor()
            ? TwoFactorChallengeController::ask($request, $user, $request->boolean('remember'), 'Password')
            : self::enter($request, $user, $request->boolean('remember'), 'Password');
    }

    /** Sign in somebody who has proved who they are. */
    public static function enter(Request $request, User $user, bool $remember, string $how): RedirectResponse
    {
        Auth::login($user, $remember);
        $request->session()->regenerate();
        // They proved it a moment ago: the pages that ask for the password again can wait.
        $request->session()->passwordConfirmed();
        app(AuditLog::class)->record(AuditAction::SignedIn, $user, subject: $how);

        return redirect()->intended(route('dashboard', absolute: false));
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): HttpResponse
    {
        $elsewhere = SsoSession::endUrl($request);
        app(AuditLog::class)->record(AuditAction::SignedOut, $request->user());
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return $elsewhere === null ? redirect('/') : Inertia::location($elsewhere);
    }
}
