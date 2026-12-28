<?php

namespace App\Http\Controllers\Settings;

use App\Enums\AuditAction;
use App\Http\Controllers\Controller;
use App\Http\Controllers\PeopleController;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Services\Audit\AuditLog;
use App\Services\People\Accounts;
use App\Services\People\Memberships;
use App\Services\People\PersonalData;
use App\Support\Confirmed;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProfileController extends Controller
{
    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('settings/profile', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => $request->session()->get('status'),
            'has_password' => $request->user()->has_password,
            'only_owner_of' => array_map(fn ($project) => $project->name, app(Memberships::class)->onlyOwnerOf($request->user())),
        ]);
    }

    /**
     * Update the user's profile settings.
     */
    public function update(ProfileUpdateRequest $request, AuditLog $audit): RedirectResponse
    {
        $request->user()->fill($request->validated());

        if ($request->user()->isDirty('email')) {
            // A new address can reset the password: a stolen session must not be enough to set it
            if (! Confirmed::recently($request)) {
                return redirect()->guest(route('password.confirm'));
            }

            $request->user()->email_verified_at = null;
            $audit->record(AuditAction::EmailChanged, $request->user(), subject: $request->user()->getOriginal('email').' → '.$request->user()->email);
        }

        $request->user()->save();

        return to_route('profile.edit');
    }

    /** Everything Hub knows about the person, in one file. */
    public function export(Request $request, PersonalData $data, AuditLog $audit): StreamedResponse
    {
        $audit->record(AuditAction::DataExported, $request->user());

        return PeopleController::file($request->user(), $data);
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request, Accounts $accounts): RedirectResponse
    {
        $user = $request->user();

        if ($user->has_password) {
            $request->validate([
                'password' => ['required', 'current_password'],
            ]);
        } elseif (! Confirmed::recently($request)) {
            // They have none to type: they prove it where they sign in, and come back to the page
            return redirect()->guest(route('password.confirm'));
        }

        // It can refuse: a project needs an owner, and the server an administrator
        $accounts->delete($user, $user);

        Auth::guard('web')->logoutCurrentDevice();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }
}
