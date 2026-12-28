<?php

namespace App\Services\Backups;

use App\Enums\AuditAction;
use App\Models\BackupDestination;
use App\Models\BackupRun;
use App\Models\User;
use App\Notifications\BackupFailed;
use App\Services\Audit\AuditLog;
use App\Services\Server\HubAdmin;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\Process\PhpExecutableFinder;
use Throwable;

/**
 * Carries out what is in the queue of the backups, one thing at a time.
 */
class Worker
{
    /** Finished runs that stay in the list, for each destination. */
    private const HISTORY = 100;

    public function __construct(private readonly BackupMaker $maker, private readonly Restorer $restorer, private readonly HubAdmin $admin, private readonly AuditLog $audit) {}

    /** A backup at every destination that is on, and once a week a test of what is there. */
    public function queueNight(): void
    {
        foreach (BackupDestination::where('enabled', true)->orderBy('id')->get() as $destination) {
            $this->queue($destination, BackupRun::BACKUP);

            if ($destination->tested_at === null || $destination->tested_at->lt(now()->subDays(7)->addHours(2))) {
                $this->queue($destination, BackupRun::TEST);
            }
        }
    }

    /** @param array<string, mixed>|null $options */
    public function queue(BackupDestination $destination, string $kind, ?User $user = null, ?string $snapshot = null, ?array $options = null): BackupRun
    {
        // Asking twice for the same backup or the same test is asking once
        $waiting = $kind === BackupRun::RESTORE ? null : $destination->runs()->where('kind', $kind)->where('status', BackupRun::QUEUED)->first();

        return $waiting ?? $destination->runs()->create(['kind' => $kind, 'status' => BackupRun::QUEUED, 'user_id' => $user?->id, 'snapshot' => $snapshot, 'options' => $options]);
    }

    /**
     * Back up now: everywhere that is on, or at one destination.
     *
     * @return Collection<int, BackupRun>
     */
    public function backUp(?int $destination, User $by): Collection
    {
        $destinations = $destination === null ? BackupDestination::where('enabled', true)->orderBy('id')->get() : BackupDestination::whereKey($destination)->get();

        if ($destinations->isEmpty()) {
            throw ValidationException::withMessages(['backups' => 'There is nowhere to send a backup: add a destination first.']);
        }

        $runs = $this->start($destinations->map(fn (BackupDestination $destination) => fn () => $this->queue($destination, BackupRun::BACKUP, $by))->all());
        $this->audit->record(AuditAction::BackupStarted, $by, subject: $destinations->pluck('name')->implode(', '));

        return $runs;
    }

    /**
     * Write the work down, then wake the one who does it. If that fails, it
     * must not be done by surprise some nights later.
     *
     * @param  list<callable(): BackupRun>  $work
     * @return Collection<int, BackupRun>
     */
    public function start(array $work): Collection
    {
        $runs = collect($work)->map(fn (callable $queue) => $queue());

        try {
            $this->wake();
        } catch (RuntimeException $e) {
            BackupRun::whereKey($runs->pluck('id'))->where('status', BackupRun::QUEUED)->delete();

            throw ValidationException::withMessages(['backups' => $e->getMessage()]);
        }

        return $runs;
    }

    /**
     * Have the queue worked through, now and not in this process: a backup
     * takes longer than a page may.
     */
    public function wake(): void
    {
        if ($this->admin->present()) {
            $this->admin->run(['backup', 'start']);

            return;
        }

        // Hub was set up by hand: it can start its own commands, only nobody keeps updates away meanwhile
        $php = (new PhpExecutableFinder)->find(false) ?: throw new RuntimeException('PHP is not in the PATH of the web server: run  php artisan hub:backup --queued  yourself.');
        Process::path(base_path())->run('nohup '.escapeshellarg($php).' artisan hub:backup --queued >/dev/null 2>&1 &');
    }

    /**
     * @param  callable(string): void  $say
     * @return bool whether everything went well
     */
    public function work(callable $say): bool
    {
        $well = true;

        BackupRun::where('status', BackupRun::RUNNING)->get()->filter->isLost()->each(
            fn (BackupRun $run) => $run->forceFill(['status' => BackupRun::FAILED, 'finished_at' => now(), 'message' => 'Cut short, by a restart of the server perhaps.'])->save(),
        );

        while (($run = BackupRun::with(['destination', 'user'])->where('status', BackupRun::QUEUED)->orderBy('id')->first()) !== null) {
            $this->perform($run);
            $say(sprintf('%s, %s: %s%s', $run->destination->name, $run->kind, $run->status, $run->message === null ? '' : '. '.$run->message));
            $well = $well && $run->status !== BackupRun::FAILED;
        }

        return $well;
    }

    private function perform(BackupRun $run): void
    {
        $run->forceFill(['status' => BackupRun::RUNNING, 'started_at' => now(), 'pid' => getmypid() ?: null])->save();

        try {
            match ($run->kind) {
                BackupRun::BACKUP => $this->maker->make($run),
                BackupRun::TEST => $this->restorer->rehearse($run),
                BackupRun::RESTORE => $this->restorer->repository($run),
                default => throw new BackupException('Hub does not know what "'.$run->kind.'" is.'),
            };
        } catch (Throwable $e) {
            report($e);
            $run->forceFill(['status' => BackupRun::FAILED, 'message' => Place::reason($e)]);
        }

        $run->forceFill(['finished_at' => now(), 'pid' => null])->save();
        $this->tell($run);

        $old = BackupRun::where('backup_destination_id', $run->backup_destination_id)->whereNotNull('finished_at')->latest('id')->skip(self::HISTORY)->take(100)->pluck('id');
        BackupRun::whereKey($old)->delete();
    }

    /** What the destination remembers of a run, and an e-mail the first time it goes wrong. */
    private function tell(BackupRun $run): void
    {
        if ($run->kind === BackupRun::RESTORE) {
            return;
        }

        $destination = $run->destination;

        if ($run->status === BackupRun::FAILED) {
            $new = $destination->failing_since === null;
            $destination->forceFill(['failing_since' => $destination->failing_since ?? now()])->save();

            if ($new && ! in_array(config('mail.default'), ['log', 'array', null], true)) {
                rescue(fn () => Notification::send(User::where('is_admin', true)->get(), new BackupFailed($run)));
            }

            return;
        }

        $destination->forceFill($run->kind === BackupRun::TEST ? ['tested_at' => now()] : ['last_ok_at' => now()]);
        $last = $destination->runs()->where('kind', $run->kind === BackupRun::TEST ? BackupRun::BACKUP : BackupRun::TEST)->whereNotNull('finished_at')->latest('id')->value('status');

        // A test that passes does not make a failed backup good, and the other way round
        if ($last !== BackupRun::FAILED) {
            $destination->forceFill(['failing_since' => null]);
        }

        $destination->save();
    }
}
