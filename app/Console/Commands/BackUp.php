<?php

namespace App\Console\Commands;

use App\Models\BackupDestination;
use App\Models\BackupRun;
use App\Services\Backups\Worker;
use App\Services\Backups\Workshop;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class BackUp extends Command
{
    protected $signature = 'hub:backup
        {--night : What happens every night: a backup, and a test once a week}
        {--queued : Only what the Backups page asked for}
        {--test : Open the last backup as a restore would, without changing anything}
        {--status : One line about the destinations, for hub-admin status}';

    protected $description = 'Send a backup to the S3 and SFTP destinations';

    public function handle(Worker $worker): int
    {
        if ($this->option('status')) {
            $this->line(BackupDestination::orderBy('id')->get()->map(fn (BackupDestination $destination) => $destination->name.', '.match (true) {
                ! $destination->enabled => 'paused',
                $destination->failing_since !== null => 'FAILING since '.$destination->failing_since->toDateString(),
                $destination->last_ok_at === null => 'no backup yet',
                default => 'the last one '.$destination->last_ok_at->diffForHumans(),
            })->implode(' · ') ?: 'nowhere: add an S3 bucket or an SFTP server on the Backups page');

            return self::SUCCESS;
        }

        // One at a time, also where there is no hub-admin to see to it
        File::ensureDirectoryExists((string) config('hub.backups.path'), 0700);
        $lock = fopen(config('hub.backups.path').'/lock', 'c');

        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            $this->components->warn('A backup is running already. It also does what was asked meanwhile.');

            return self::SUCCESS;
        }

        Workshop::sweep();

        if ($this->option('night')) {
            $worker->queueNight();
        } elseif (! $this->option('queued')) {
            $destinations = BackupDestination::where('enabled', true)->orderBy('id')->get();

            if ($destinations->isEmpty()) {
                $this->components->warn('There is nowhere to send a backup: add a destination on the Backups page.');

                return self::FAILURE;
            }

            $destinations->each(fn (BackupDestination $destination) => $worker->queue($destination, $this->option('test') ? BackupRun::TEST : BackupRun::BACKUP));
        }

        return $worker->work(fn (string $line) => $this->line(now()->format('Y-m-d H:i:s').'  '.$line)) ? self::SUCCESS : self::FAILURE;
    }
}
