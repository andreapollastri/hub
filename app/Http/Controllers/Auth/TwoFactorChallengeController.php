<?php

namespace App\Http\Controllers\Auth;

use App\Enums\AuditAction;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Security\TwoFactor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The step between a right password, or a provider that leaves this to Hub, and
 * being signed in, for whoever has a second factor. Until it is passed the session only remembers who asked.
 */
class TwoFactorChallengeController extends Controller
{
    private const SESSION_KEY = 'login.two_factor';

    private const MINUTES = 10;

    /** Remember who it is and how they proved it, and ask for the code. */
    public static function ask(Request $request, User $user, bool $remember, string $how): RedirectResponse
    {
        $request->session()->put(self::SESSION_KEY, ['id' => $user->id, 'remember' => $remember, 'how' => $how, 'until' => now()->addMinutes(self::MINUTES)->timestamp]);

        return to_route('two-factor.login');
    }

    public function create(Request $request): Response|RedirectResponse
    {
        return $this->waiting($request) === null ? to_route('login') : Inertia::render('auth/two-factor-challenge');
    }

    public function store(Request $request, TwoFactor $twoFactor, AuditLog $audit): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:40']]);
        $user = $this->waiting($request);

        if ($user === null) {
            return to_route('login')->with('status', 'That took too long. Sign in again.');
        }

        // By person and not by address: whoever knows the password must not try codes from many places.
        $limit = 'two-factor|'.$user->id;

        if (RateLimiter::tooManyAttempts($limit, 5)) {
            throw ValidationException::withMessages(['code' => __('auth.throttle', ['seconds' => RateLimiter::availableIn($limit), 'minutes' => 1])]);
        }

        if (! $twoFactor->accepts($user, $data['code'])) {
            RateLimiter::hit($limit);
            $how = $request->session()->get(self::SESSION_KEY)['how'] ?? 'Password';
            $audit->record(AuditAction::SignInFailed, $user, subject: ($how === 'Password' ? 'Right password' : $how).', wrong second factor');

            throw ValidationException::withMessages(['code' => 'This code does not work. Codes last half a minute and work once.']);
        }

        RateLimiter::clear($limit);
        $waited = $request->session()->pull(self::SESSION_KEY);

        return AuthenticatedSessionController::enter($request, $user, (bool) $waited['remember'], ($waited['how'] ?? 'Password').' and second factor');
    }

    private function waiting(Request $request): ?User
    {
        $waiting = $request->session()->get(self::SESSION_KEY);

        return is_array($waiting) && $waiting['until'] >= now()->timestamp ? User::find($waiting['id']) : null;
    }
}
