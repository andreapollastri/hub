<?php

namespace App\Http\Controllers\Api;

use App\Enums\AuditAction;
use App\Http\Resources\ProjectResource;
use App\Models\BackupDestination;
use App\Models\BackupRun;
use App\Models\Project;
use App\Services\Audit\AuditLog;
use App\Services\Backups\Worker;
use App\Services\Server\Updates;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * This Hub itself, for administrators: its version, its updates, its backups
 * and all of its projects.
 */
class ServerController extends Controller
{
    public function __construct(private readonly Updates $updates, private readonly AuditLog $audit) {}

    /** What a monitor asks: is it up to date, are the backups made. */
    public function show(): JsonResponse
    {
        $updates = $this->updates->present();

        return $this->data([
            'version' => config('app.version'),
            'updates' => [
                ...array_intersect_key($updates, array_flip(['managed', 'channel', 'automatic', 'nightly', 'available', 'checked_at', 'running'])),
                'last' => $updates['last'] === null ? null : array_diff_key($updates['last'], ['log' => true]),
            ],
            'backups' => [
                'destinations' => BackupDestination::orderBy('id')->get()->map(fn (BackupDestination $destination) => [
                    'id' => $destination->id, 'name' => $destination->name, 'driver' => $destination->driver, 'enabled' => $destination->enabled,
                    'last_ok_at' => $destination->last_ok_at?->timestamp, 'tested_at' => $destination->tested_at?->timestamp, 'failing_since' => $destination->failing_since?->timestamp, 'late' => $destination->isLate(),
                ]),
                'running' => BackupRun::active()->exists(),
            ],
        ]);
    }

    /** Every project of the server, also the ones the administrator is not in. */
    public function projects(Request $request): AnonymousResourceCollection
    {
        $mine = $request->user()->projects()->withCount(['repositories', 'members'])->get()->keyBy('id');
        $page = Project::withCount(['repositories', 'members'])->orderBy('name')->orderBy('id')->simplePaginate($this->perPage($request, self::ALL))->withQueryString();

        return ProjectResource::collection($page->through(fn (Project $project) => $mine->get($project->id) ?? $project));
    }

    /** Follow another channel, or turn the update of every night on and off. */
    public function setUpdates(Request $request): JsonResponse
    {
        $data = $request->validate(['channel' => ['in:stable,beta'], 'automatic' => ['boolean']]);

        return $this->ask(function () use ($data, $request) {
            if (isset($data['channel'])) {
                $this->updates->follow($data['channel']);
                $this->audit->record(AuditAction::UpdatesChanged, $request->user(), subject: 'Channel: '.$data['channel']);
            }

            if (isset($data['automatic'])) {
                $this->updates->automatic((bool) $data['automatic']);
                $this->audit->record(AuditAction::UpdatesChanged, $request->user(), subject: 'Every night: '.($data['automatic'] ? 'on' : 'off'));
            }
        });
    }

    /** Look for a new version now. */
    public function checkUpdates(): JsonResponse
    {
        return $this->ask(fn () => $this->updates->check());
    }

    /** Update now. Hub answers 503 for a moment while it switches. */
    public function update(Request $request): JsonResponse
    {
        $force = $request->boolean('force');

        return $this->ask(function () use ($request, $force) {
            $this->updates->start($force);
            $this->audit->record(AuditAction::UpdateStarted, $request->user(), subject: $force ? 'Forced' : $this->updates->present()['available']);
        }, 202);
    }

    public function backups(Request $request): AnonymousResourceCollection
    {
        return $this->page(BackupRun::with(['destination', 'user'])->latest('id')->simplePaginate($this->perPage($request)), fn (BackupRun $run) => $run->present());
    }

    /** Back up now, everywhere or at one destination. */
    public function backUp(Request $request, Worker $worker): JsonResponse
    {
        $id = $request->validate(['destination' => ['nullable', 'integer', 'exists:backup_destinations,id']])['destination'] ?? null;

        return $this->data($worker->backUp($id === null ? null : (int) $id, $request->user())->map(fn (BackupRun $run) => $run->load(['destination', 'user'])->present()), 202);
    }

    private function ask(Closure $what, int $status = 200): JsonResponse
    {
        abort_unless($this->updates->managed(), 404, 'This Hub does not update itself.');

        try {
            $what();
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['updates' => $e->getMessage()]);
        }

        return $this->show()->setStatusCode($status);
    }
}
