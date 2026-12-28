<?php

namespace App\Providers;

use App\Services\Audit\AuditLog;
use App\Support\SQLiteConnection;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One for the whole request: it remembers when somebody came in over SSH
        $this->app->singleton(AuditLog::class);

        Connection::resolverFor('sqlite', fn (...$arguments) => new SQLiteConnection(...$arguments));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute((int) config('hub.api.per_minute'))->by('api:'.($request->user()?->id ?: $request->ip())));
    }
}
