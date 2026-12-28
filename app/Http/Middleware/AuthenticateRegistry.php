<?php

namespace App\Http\Middleware;

use App\Services\Packages\Client;
use App\Support\TokenAuth;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Composer and npm reach the registry without a session: every request
 * carries a token, and nothing is answered without one. The controllers find
 * who asks in the "client" attribute of the request.
 */
class AuthenticateRegistry
{
    public function handle(Request $request, Closure $next, string $client): Response
    {
        abort_unless((bool) config('hub.packages.enabled'), 404);

        $asking = Client::from(TokenAuth::plain($request));

        if ($asking === null) {
            return $this->refuse($client, 401, 'Sign in with an access token of this server.', ['WWW-Authenticate' => 'Basic realm="Hub", charset="UTF-8"']);
        }

        // Every other method reads: npm and Composer ask for advisories with a POST.
        if ($request->isMethod('PUT') && ! $asking->publishes) {
            return $this->refuse($client, 403, $asking->label.' is read only: it installs packages, it does not publish them.');
        }

        $request->setUserResolver(fn () => $asking->user);
        $request->attributes->set('client', $asking);

        return $next($request);
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function refuse(string $client, int $status, string $message, array $headers = []): Response
    {
        return $client === 'npm'
            ? response()->json(['error' => $message], $status, $headers)
            : response($message."\n", $status, $headers + ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
