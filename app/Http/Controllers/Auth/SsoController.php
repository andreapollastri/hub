<?php

namespace App\Http\Controllers\Auth;

use App\Enums\AuditAction;
use App\Http\Controllers\Controller;
use App\Models\Invitation;
use App\Models\SsoProvider;
use App\Services\Audit\AuditLog;
use App\Services\Sso\OidcClient;
use App\Services\Sso\SsoException;
use App\Services\Sso\SsoProvisioner;
use App\Services\Sso\SsoSession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Sign in through an OpenID Connect provider: Authorization Code flow with
 * PKCE. Whoever is signed in already goes there to prove it is them.
 */
class SsoController extends Controller
{
    private const MINUTES = 10;

    public function redirect(Request $request, string $provider): RedirectResponse
    {
        $provider = SsoProvider::findUsable($provider) ?? abort(404);

        // The launcher of the provider, opened by somebody who is in already
        if ($request->user() !== null && ! $request->boolean('confirm') && ! $request->boolean('connect')) {
            return to_route('dashboard');
        }

        if ($request->boolean('connect')) {
            $request->session()->put('url.intended', route('security.show'));
        }

        try {
            // From the page of an invitation: the link is as good with another address
            return $this->send($request, $provider, Invitation::findUsable($request->string('invitation')->value())?->id);
        } catch (SsoException $e) {
            return $this->fail($request, $provider, $e);
        }
    }

    public function callback(Request $request, string $provider, SsoProvisioner $provisioner): RedirectResponse
    {
        $provider = SsoProvider::findUsable($provider) ?? abort(404);
        $here = $request->user();

        try {
            $attempt = $request->session()->pull($this->key($provider));

            if (! is_array($attempt) || ! is_string($request->query('state')) || ! hash_equals($attempt['state'], $request->query('state')) || now()->timestamp > $attempt['until']) {
                throw SsoException::because('expired, or from another browser', 'That took too long, or it was started in another browser. Try again.');
            }

            if ($request->filled('error') || ! is_string($request->query('code')) || $request->query('code') === '') {
                throw SsoException::because(
                    'the provider said '.($request->filled('error') ? Str::limit($request->string('error')->value(), 60, '') : 'nothing'),
                    $provider->name.' did not complete the sign-in. Try again.',
                );
            }

            $client = OidcClient::for($provider);
            $tokens = $client->exchange($request->query('code'), $provider->callbackUrl(), $attempt['verifier']);
            $claims = $client->verifyIdToken($tokens['id_token'], $attempt['nonce']);

            // A provider that keeps people signed in for days says when they last proved who they are.
            // One that does not say is believed.
            $now = now()->timestamp;
            $proved = is_numeric($claims['auth_time'] ?? null) ? min($now, (int) $claims['auth_time']) : $now;

            if ($here !== null && $now - $proved > config('auth.password_timeout')) {
                return $attempt['fresh']
                    ? throw SsoException::because('an old proof', $provider->name.' did not ask who you are again. Sign out there, and try once more.')
                    : $this->send($request, $provider, fresh: true);
            }

            if (! isset($claims[$provider->email_claim]) && $tokens['access_token'] !== null) {
                // What is in the verified token wins over what UserInfo says
                $claims += $client->userInfo($tokens['access_token'], (string) $claims['sub']);
            }

            $user = $provisioner->resolve($provider, $claims, Invitation::where('expires_at', '>', now())->find($attempt['invitation']), $here);
        } catch (SsoException $e) {
            return $this->fail($request, $provider, $e);
        }

        SsoSession::start($request, $provider, $user, $tokens['id_token']);

        if ($here !== null) {
            $request->session()->put('auth.password_confirmed_at', $proved);

            return redirect()->intended(route('dashboard', absolute: false));
        }

        if ($provider->requires_second_factor && $user->hasTwoFactor()) {
            return TwoFactorChallengeController::ask($request, $user, false, $provider->name);
        }

        $response = AuthenticatedSessionController::enter($request, $user, false, $provider->name);
        $request->session()->put('auth.password_confirmed_at', $proved);

        return $response;
    }

    /** @param bool $fresh the provider has to ask who they are, also when it knows them */
    private function send(Request $request, SsoProvider $provider, ?int $invitation = null, bool $fresh = false): RedirectResponse
    {
        $attempt = [
            'state' => Str::random(48),
            'nonce' => Str::random(48),
            'verifier' => Str::random(96),
            'invitation' => $invitation,
            'fresh' => $fresh,
            'until' => now()->addMinutes(self::MINUTES)->timestamp,
        ];
        $url = OidcClient::for($provider)->authorizationUrl($provider->callbackUrl(), $attempt['state'], $attempt['nonce'], $attempt['verifier'], $fresh);
        $request->session()->put($this->key($provider), $attempt);

        return redirect()->away($url);
    }

    private function fail(Request $request, SsoProvider $provider, SsoException $e): RedirectResponse
    {
        app(AuditLog::class)->record(AuditAction::SignInFailed, $request->user(), subject: $provider->name.': '.$e->reason);

        return to_route($request->user() === null ? 'login' : 'password.confirm')->withErrors(['sso' => $e->getMessage()]);
    }

    private function key(SsoProvider $provider): string
    {
        return 'login.sso.'.$provider->slug;
    }
}
