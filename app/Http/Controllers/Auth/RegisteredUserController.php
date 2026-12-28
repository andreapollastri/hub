<?php

namespace App\Http\Controllers\Auth;

use App\Enums\AuditAction;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\People\PeopleSettings;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class RegisteredUserController extends Controller
{
    /**
     * Show the registration page.
     */
    public function create(): Response
    {
        abort_unless(PeopleSettings::strangersCanRegister(), 404);

        return Inertia::render('auth/register');
    }

    /**
     * Handle an incoming registration request.
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        abort_unless(PeopleSettings::strangersCanRegister(), 404);

        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|lowercase|email|max:255|unique:'.User::class,
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
        ]);

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
        ]);

        // Somebody has to be able to change what belongs to the whole server: the first account can.
        if (User::where('is_admin', true)->doesntExist()) {
            $user->forceFill(['is_admin' => true, 'email_verified_at' => now()])->save();
        }

        event(new Registered($user));

        app(AuditLog::class)->record(AuditAction::Registered, $user);
        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->passwordConfirmed();

        return to_route('dashboard');
    }
}
