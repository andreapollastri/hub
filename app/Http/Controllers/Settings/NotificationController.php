<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Services\Notices\Choices;
use App\Support\Mail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class NotificationController extends Controller
{
    public function edit(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('settings/notifications', Choices::of($user) + [
            'email' => $user->email,
            'mail_works' => Mail::works(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        Choices::save($request->user(), $request->only('topics', 'projects'));

        return to_route('notifications.edit');
    }
}
