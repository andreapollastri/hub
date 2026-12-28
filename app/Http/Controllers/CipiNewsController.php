<?php

namespace App\Http\Controllers;

use App\Jobs\AskServer;
use App\Models\Server;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * A server with Cipi says that something it deploys changed.
 *
 * The signature says that it is that server. What it writes is not used: Hub
 * asks it again, with its own token.
 */
class CipiNewsController extends Controller
{
    public function __invoke(Request $request, string $key): Response
    {
        $server = Server::firstWhere('key', $key);
        // Without a secret nobody can have signed it
        abort_if(blank($server?->webhook_secret), 404);
        abort_unless(hash_equals('sha256='.hash_hmac('sha256', $request->getContent(), $server->webhook_secret), (string) $request->header('X-Cipi-Signature')), 404);

        $server->forceFill(['heard_at' => now()])->save();
        AskServer::dispatch($server->id);

        return response()->noContent();
    }
}
