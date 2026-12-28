<?php

namespace App\Http\Controllers;

use App\Enums\AuditAction;
use App\Services\Audit\AuditLog;
use App\Services\Server\Updates;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * The updates of Hub itself, for administrators: which builds it follows, the
 * update of every night, and an update now.
 */
class UpdateController extends Controller
{
    public function __construct(private readonly Updates $updates, private readonly AuditLog $audit) {}

    public function index(): Response
    {
        return Inertia::render('server/updates', ['updates' => $this->updates->present()]);
    }

    /** What the page asks every few seconds while an update runs. Hub answers 503 while it switches. */
    public function status(): JsonResponse
    {
        return response()->json(['running' => $this->updates->running(), 'message' => $this->updates->present()['message']]);
    }

    public function check(): RedirectResponse
    {
        return $this->ask(fn () => $this->updates->check());
    }

    public function start(Request $request): RedirectResponse
    {
        $force = $request->boolean('force');

        return $this->ask(function () use ($request, $force) {
            $this->updates->start($force);
            $this->audit->record(AuditAction::UpdateStarted, $request->user(), subject: $force ? 'Forced' : $this->updates->present()['available']);
        });
    }

    public function channel(Request $request): RedirectResponse
    {
        $channel = $request->validate(['channel' => ['required', Rule::in(['stable', 'beta'])]])['channel'];

        return $this->ask(function () use ($request, $channel) {
            $this->updates->follow($channel);
            $this->audit->record(AuditAction::UpdatesChanged, $request->user(), subject: 'Channel: '.$channel);
        });
    }

    public function automatic(Request $request): RedirectResponse
    {
        $request->validate(['automatic' => ['required', 'boolean']]);
        $on = $request->boolean('automatic');

        return $this->ask(function () use ($request, $on) {
            $this->updates->automatic($on);
            $this->audit->record(AuditAction::UpdatesChanged, $request->user(), subject: 'Every night: '.($on ? 'on' : 'off'));
        });
    }

    private function ask(Closure $what): RedirectResponse
    {
        abort_unless($this->updates->managed(), 404);

        try {
            $what();
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['updates' => $e->getMessage()]);
        }

        return to_route('updates.index');
    }
}
