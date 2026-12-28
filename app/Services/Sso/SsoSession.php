<?php

namespace App\Services\Sso;

use App\Models\SsoProvider;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * What a session remembers of a sign-in that came through a provider. It
 * counts only for the account that signed in that way.
 */
final class SsoSession
{
    private const KEY = 'auth.sso';

    public static function start(Request $request, SsoProvider $provider, User $user, string $idToken): void
    {
        $request->session()->put(self::KEY, [
            'user_id' => $user->id,
            'provider' => $provider->slug,
            // The provider answers for the second factor, unless it is set up to leave it to Hub
            'second_factor' => ! $provider->requires_second_factor,
            // Only to sign out there too
            'id_token' => $provider->logout_at_provider ? $idToken : null,
        ]);
    }

    /** For who signs in another way: what a provider said before does not count any more. */
    public static function forget(Request $request): void
    {
        $request->session()->forget(self::KEY);
    }

    /**
     * @return array{user_id: int, provider: string, second_factor: bool, id_token: string|null}|null
     */
    public static function of(Request $request): ?array
    {
        $data = $request->hasSession() ? $request->session()->get(self::KEY) : null;

        return is_array($data) && $request->user() !== null && $data['user_id'] === $request->user()->id ? $data : null;
    }

    public static function answersForTheSecondFactor(Request $request): bool
    {
        return self::of($request)['second_factor'] ?? false;
    }

    /** Where the browser goes to sign out at the provider too, when it is set up for it. */
    public static function endUrl(Request $request): ?string
    {
        $session = self::of($request);
        $provider = $session === null || $session['id_token'] === null ? null : SsoProvider::findUsable($session['provider']);

        return $provider?->logout_at_provider ? OidcClient::for($provider)->endSessionUrl($session['id_token'], route('login')) : null;
    }
}
