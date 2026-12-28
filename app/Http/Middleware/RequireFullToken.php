<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * What the pages ask the password for again: who gets in, what goes away, the
 * whole server. A token that a tool uses every day does not do it, so one
 * that leaks from there does not either.
 */
class RequireFullToken
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_if($request->user()?->everydayToken === true, 403, 'This token is for everyday work. Create one for "Everything" at '.route('tokens.index'));

        return $next($request);
    }
}
