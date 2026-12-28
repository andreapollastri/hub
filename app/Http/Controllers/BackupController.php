<?php

namespace App\Http\Controllers;

use App\Enums\AuditAction;
use App\Models\BackupDestination;
use App\Models\BackupRun;
use App\Models\Project;
use App\Models\Repository;
use App\Services\Audit\AuditLog;
use App\Services\Backups\BackupSettings;
use App\Services\Backups\Place;
use App\Services\Backups\Places;
use App\Services\Backups\RecoverySheet;
use App\Services\Backups\Restorer;
use App\Services\Backups\Retention;
use App\Services\Backups\Worker;
use App\Services\Server\HubAdmin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Throwable;

/**
 * The backups that leave this server, for administrators: where they go, what
 * is there, and bringing a repository back.
 */
class BackupController extends Controller
{
    public function __construct(
        private readonly BackupSettings $settings,
        private readonly Places $places,
        private readonly Worker $worker,
        private readonly AuditLog $audit,
    ) {}

    public function index(HubAdmin $admin, RecoverySheet $sheet): Response
    {
        $keep = $this->settings->retention();

        return Inertia::render('server/backups', [
            'destinations' => BackupDestination::orderBy('id')->get()->map(fn (BackupDestination $destination) => $this->present($destination)),
            'runs' => BackupRun::with(['destination', 'user'])->latest('id')->limit(30)->get()->map->present(),
            'settings' => ['daily' => $keep->daily, 'weekly' => $keep->weekly, 'monthly' => $keep->monthly, 'mirrors' => $this->settings->mirrors()],
            'sheet' => rescue(fn () => $sheet->state(), 'never', false),
            'ssh_key' => rescue(fn () => $this->settings->sshPublicKey(), '', false),
            // Without hub-admin nobody runs the nightly one
            'nightly' => $admin->present(),
        ]);
    }

    /** What the pages ask every few seconds while something runs. */
    public function status(): JsonResponse
    {
        return response()->json(['runs' => BackupRun::with(['destination', 'user'])->active()->orderBy('id')->get()->map->present()->values()]);
    }

    public function start(Request $request): RedirectResponse
    {
        $id = $request->validate(['destination' => ['nullable', 'integer', 'exists:backup_destinations,id']])['destination'] ?? null;
        $destinations = $id === null ? BackupDestination::where('enabled', true)->orderBy('id')->get() : BackupDestination::whereKey($id)->get();

        if ($destinations->isEmpty()) {
            throw ValidationException::withMessages(['backups' => 'There is nowhere to send a backup: add a destination first.']);
        }

        $this->queue($destinations->map(fn (BackupDestination $destination) => fn () => $this->worker->queue($destination, BackupRun::BACKUP, $request->user()))->all());
        $this->audit->record(AuditAction::BackupStarted, $request->user(), subject: $destinations->pluck('name')->implode(', '));

        return back();
    }

    public function test(Request $request, BackupDestination $destination): RedirectResponse
    {
        $this->queue([fn () => $this->worker->queue($destination, BackupRun::TEST, $request->user())]);

        return back();
    }

    public function settings(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'daily' => ['required', 'integer', 'between:1,365'],
            'weekly' => ['required', 'integer', 'between:0,104'],
            'monthly' => ['required', 'integer', 'between:0,120'],
            'mirrors' => ['required', 'boolean'],
        ]);

        $this->settings->change(new Retention((int) $data['daily'], (int) $data['weekly'], (int) $data['monthly']), (bool) $data['mirrors']);
        $this->audit->record(AuditAction::BackupsChanged, $request->user(), subject: "Kept: {$data['daily']} daily, {$data['weekly']} weekly, {$data['monthly']} monthly".($data['mirrors'] ? ', with the mirrored packages' : ''));

        return back();
    }

    /** The one time the keys of the backups leave this server. */
    public function sheet(Request $request, RecoverySheet $sheet): SymfonyResponse
    {
        // Back here from the page that asks for the password, which would show a file instead of saving it
        if ($request->hasHeader('X-Inertia')) {
            return Inertia::location(route('backups.index'));
        }

        $text = $sheet->write();
        $sheet->markSaved();
        $this->audit->record(AuditAction::RecoverySheetRead, $request->user());

        return response($text, 200, [
            'Content-Type' => 'application/json',
            'Content-Disposition' => 'attachment; filename="hub-recovery.json"',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $destination = $this->save($request, new BackupDestination);
        $this->audit->record(AuditAction::BackupsChanged, $request->user(), subject: 'Added: '.$destination->name, details: ['place' => $destination->place()]);

        return to_route('backups.index');
    }

    public function update(Request $request, BackupDestination $destination): RedirectResponse
    {
        $this->save($request, $destination);
        $this->audit->record(AuditAction::BackupsChanged, $request->user(), subject: 'Changed: '.$destination->name, details: ['place' => $destination->place()]);

        return to_route('backups.index');
    }

    public function pause(Request $request, BackupDestination $destination): RedirectResponse
    {
        $request->validate(['enabled' => ['required', 'boolean']]);
        $destination->update(['enabled' => $request->boolean('enabled')]);
        $this->audit->record(AuditAction::BackupsChanged, $request->user(), subject: ($destination->enabled ? 'Resumed: ' : 'Paused: ').$destination->name);

        return back();
    }

    /** The backups that are there stay there. */
    public function destroy(Request $request, BackupDestination $destination): RedirectResponse
    {
        if ($destination->runs()->active()->get()->reject->isLost()->isNotEmpty()) {
            throw ValidationException::withMessages(['backups' => 'Something is running there: wait until it is done.']);
        }

        $destination->delete();
        $this->audit->record(AuditAction::BackupsChanged, $request->user(), subject: 'Removed: '.$destination->name);

        return to_route('backups.index');
    }

    /** What is there, read from there: the page shows what a restore would find. */
    public function show(Request $request, BackupDestination $destination): Response
    {
        $snapshots = [];
        $manifest = null;
        $error = null;

        try {
            $place = $this->places->open($destination, patient: false);
            $snapshots = $place->snapshots();
            $name = $request->string('snapshot')->toString() ?: ($snapshots[0] ?? null);
            $manifest = $name === null ? null : $place->manifest($name, $this->settings->recoveryKey());
        } catch (Throwable $e) {
            $error = Place::reason($e);
        }

        $here = Repository::with('project')->whereIn('storage_key', array_column($manifest?->repositories ?? [], 'key'))->get()->keyBy('storage_key');
        $projects = Project::orderBy('name')->get(['id', 'name', 'slug']);

        return Inertia::render('server/backup', [
            'destination' => $this->present($destination),
            'snapshots' => $snapshots,
            'error' => $error,
            'projects' => $projects,
            'runs' => $destination->runs()->with(['destination', 'user'])->where('kind', BackupRun::RESTORE)->latest('id')->limit(5)->get()->map->present(),
            'snapshot' => $manifest === null ? null : [
                'name' => $manifest->name,
                'size' => $manifest->size(),
                'problems' => $manifest->problems,
                'packages' => count($manifest->packages),
                'archive' => $manifest->archive['path'],
                'repositories' => array_map(fn (array $file) => [
                    'key' => $file['key'],
                    'name' => $file['name'],
                    'project_id' => $projects->firstWhere('slug', $file['project'])?->id,
                    'branches' => $file['branches'],
                    'size' => $file['size'],
                    'path' => $file['path'],
                    'saved_at' => $file['saved_at'],
                    // What it is called now, if it is still in Hub
                    'here' => $here->get($file['key'])?->fullName(),
                ], $manifest->repositories),
            ],
        ]);
    }

    public function restore(Request $request, BackupDestination $destination): RedirectResponse
    {
        $data = $request->validate([
            'snapshot' => ['required', 'string', 'regex:/^\d{8}-\d{6}$/'],
            'repository' => ['required', 'string', 'max:64'],
            'mode' => ['required', Rule::in([Restorer::COPY, Restorer::REPLACE])],
            'project' => ['nullable', 'required_if:mode,'.Restorer::COPY, 'integer', 'exists:projects,id'],
        ], ['project.required_if' => 'Choose the project to put it in.']);

        $this->queue([fn () => $this->worker->queue($destination, BackupRun::RESTORE, $request->user(), $data['snapshot'], [
            'repository' => $data['repository'], 'mode' => $data['mode'], 'project' => $data['project'] ?? null,
        ])]);

        return back();
    }

    /**
     * Write the work down, then wake the one who does it. If that fails, it
     * must not be done by surprise some nights later.
     *
     * @param  list<callable(): BackupRun>  $work
     */
    private function queue(array $work): void
    {
        $runs = array_map(fn (callable $queue) => $queue(), $work);

        try {
            $this->worker->wake();
        } catch (RuntimeException $e) {
            BackupRun::whereKey(array_column($runs, 'id'))->where('status', BackupRun::QUEUED)->delete();

            throw ValidationException::withMessages(['backups' => $e->getMessage()]);
        }
    }

    /** A destination is saved when a file can be written there, read back and deleted. */
    private function save(Request $request, BackupDestination $destination): BackupDestination
    {
        $driver = $destination->driver ?? $request->input('driver');
        $old = $destination->exists ? $destination->config : [];
        $secret = fn (string $name) => $destination->exists && ($old[$name] ?? null) !== null ? 'nullable' : 'required';

        $data = $request->validate([
            'name' => ['required', 'string', 'max:60', Rule::unique('backup_destinations')->ignore($destination)],
            'driver' => [$destination->exists ? 'nullable' : 'required', Rule::in([BackupDestination::S3, BackupDestination::SFTP])],
        ] + ($driver === BackupDestination::SFTP ? [
            'host' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9.:_-]+$/'],
            'port' => ['required', 'integer', 'between:1,65535'],
            'username' => ['required', 'string', 'max:64', 'regex:/^[^\s\/:]+$/'],
            'auth' => ['required', Rule::in(['key', 'password'])],
            'password' => ['exclude_unless:auth,password', $secret('password'), 'string', 'max:1024'],
            'path' => ['required', 'string', 'max:500', 'not_regex:#(^|/)\.\.(/|$)|[\x00-\x1f\\\\]#', 'not_regex:#^/*$#'],
        ] : [
            'endpoint' => ['nullable', 'url:http,https', 'max:255'],
            'region' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],
            'bucket' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9._-]+$/'],
            'path' => ['nullable', 'string', 'max:500', 'not_regex:#(^|/)\.\.(/|$)|[\x00-\x1f\\\\]#'],
            'key' => ['required', 'string', 'max:255'],
            'secret' => [$secret('secret'), 'string', 'max:1024'],
        ]), [
            'path.not_regex' => 'Write the path of a directory, without "..".',
            'endpoint.url' => 'Write the whole address: https://s3.example.com. Leave it empty for Amazon.',
        ]);

        $config = collect($data)->except(['name', 'driver'])->all();

        if ($driver === BackupDestination::SFTP) {
            $config['port'] = (int) $config['port'];
            $config['password'] = $config['auth'] === 'password' ? ($config['password'] ?? $old['password'] ?? null) : null;
            $config['path'] = rtrim($config['path'], '/');
        } else {
            $config['secret'] ??= $old['secret'] ?? null;
            $config['endpoint'] = rtrim((string) ($config['endpoint'] ?? ''), '/');
            $config['path'] = trim((string) ($config['path'] ?? ''), '/');
        }

        $destination->fill(['name' => $data['name'], 'driver' => $driver, 'config' => $config]);

        try {
            if ($driver === BackupDestination::SFTP) {
                $destination->config = $config = ['host_key' => $this->places->hostKey($config['host'], $config['port'])] + $config;
            }

            $place = $this->places->open($destination, patient: false);
            $place->check();
            $place->claim($this->settings->hubId(), url('/'));
        } catch (Throwable $e) {
            throw ValidationException::withMessages(['connection' => Place::reason($e)]);
        }

        // It works now, whatever was wrong before
        $destination->forceFill(['failing_since' => null])->save();

        return $destination;
    }

    /** @return array<string, mixed> */
    private function present(BackupDestination $destination): array
    {
        return [
            'id' => $destination->id,
            'name' => $destination->name,
            'driver' => $destination->driver,
            'place' => rescue(fn () => $destination->place(), 'Its settings cannot be read: the APP_KEY of this Hub changed', false),
            'config' => rescue(fn () => $destination->visibleConfig(), [], false),
            'enabled' => $destination->enabled,
            'last_ok_at' => $destination->last_ok_at?->timestamp,
            'tested_at' => $destination->tested_at?->timestamp,
            'failing_since' => $destination->failing_since?->timestamp,
            'late' => $destination->isLate(),
        ];
    }
}
