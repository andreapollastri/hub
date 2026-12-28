<?php

use App\Http\Controllers\CipiNewsController;
use App\Http\Middleware\AuthenticateApiToken;
use App\Http\Middleware\CurrentAddress;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\KnowThePerson;
use App\Http\Middleware\RequireAdmin;
use App\Http\Middleware\RequireFullToken;
use App\Http\Middleware\RequireTwoFactor;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            Route::prefix('git')->group(base_path('routes/git.php'));
            Route::group([], base_path('routes/registry.php'));
            // Cipi calls it, signed: there is no session and nobody to sign in
            Route::post('cipi/{key}', CipiNewsController::class)->middleware('throttle:60,1')->name('cipi.news');
        },
    )
    ->withMiddleware(function (Middleware $middleware) {
        // File contents from the web editor must reach git byte for byte.
        $middleware->trimStrings(except: ['content']);

        // The token comes first: whoever has none learns nothing about what exists.
        $middleware->api(prepend: [
            AuthenticateApiToken::class,
            'throttle:api',
        ]);

        $middleware->api(append: CurrentAddress::class);

        // Before what is in the address is looked up, or the answer would tell what exists
        $middleware->prependToPriorityList(SubstituteBindings::class, RequireFullToken::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, RequireAdmin::class);

        $middleware->web(append: [
            KnowThePerson::class,
            HandleInertiaRequests::class,
            RequireTwoFactor::class,
            CurrentAddress::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());

        // The default message names what was not found, and so tells a project that
        // does not exist from one that is only somebody else's.
        $exceptions->render(fn (NotFoundHttpException $e, Request $request) => ($request->is('api/*') || $request->expectsJson())
            ? response()->json(['message' => $e->getPrevious() !== null || $e->getMessage() === '' ? 'Not found.' : $e->getMessage()], 404)
            : null);
    })->create();
