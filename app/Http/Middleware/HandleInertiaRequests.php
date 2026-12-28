<?php

namespace App\Http\Middleware;

use App\Models\BackupDestination;
use Illuminate\Foundation\Inspiring;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        [$message, $author] = str(Inspiring::quotes()->random())->explode('-');

        return array_merge(parent::share($request), [
            ...parent::share($request),
            'name' => config('app.name'),
            // For whoever is signed in: a visitor has no reason to know which release this is.
            'version' => $request->user() ? config('app.version') : null,
            'quote' => ['message' => trim($message), 'author' => trim($author)],
            'auth' => [
                'user' => $request->user(),
            ],
            // The Clone dialog opens on the way that is ready for this person.
            'has_ssh_keys' => fn () => (bool) $request->user()?->sshKeys()->exists(),
            // A mark beside Backups, for the administrators: a backup that fails is found out before it is needed.
            'backups_in_trouble' => fn () => (bool) $request->user()?->isAdmin() && BackupDestination::inTrouble()->exists(),
            // A link that was just made, for an invitation or a password: shown once too
            'secret_link' => fn () => $request->hasSession() ? $request->session()->get('secret_link') : null,
            // An access token that was just made: shown once, on the page it was asked from.
            'new_token' => fn () => $request->hasSession() ? $request->session()->get('new_token') : null,
        ]);
    }
}
