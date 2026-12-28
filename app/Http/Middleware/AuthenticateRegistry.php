<?php

namespace App\Http\Middleware;

use App\Support\TokenAuth;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Composer and npm reach the registry without a session: every request
 * carries an access token, and nothing is answered without one.
 */
class AuthenticateRegistry
{
    public function handle(Request $request, Closure $next, string $client): Response
    {
        abort_unless((bool) config('hub.packages.enabled'), 404);

        $user = TokenAuth::user($request);

        if ($user === null) {
            $message = 'Sign in with an access token of this server.';
            $headers = ['WWW-Authenticate' => 'Basic realm="Hub", charset="UTF-8"'];

            return $client === 'npm'
                ? response()->json(['error' => $message], 401, $headers)
                : response($message."\n", 401, $headers + ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        $request->setUserResolver(fn () => $user);

        return $next($request);
    }
}
