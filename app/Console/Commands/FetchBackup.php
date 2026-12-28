<?php

namespace App\Console\Commands;

use App\Models\BackupDestination;
use App\Services\Backups\BackupException;
use App\Services\Backups\BackupSettings;
use App\Services\Backups\Manifest;
use App\Services\Backups\Place;
use App\Services\Backups\Places;
use App\Services\Backups\RecoverySheet;
use App\Services\Backups\Restorer;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Throwable;

/**
 * The first half of  hub-admin restore offsite : finds a backup, says what
 * is in it, and downloads it into a directory. hub-admin does the rest.
 */
class FetchBackup extends Command
{
    protected $signature = 'hub:backup-fetch
        {to : An empty directory}
        {--sheet= : A recovery sheet, on a server that does not know the destinations}
        {--destination= : The name of a destination, when there are more}
        {--snapshot= : The name of a backup (20261228-031700) instead of the last one}
        {--look : Only say what would be restored}';

    protected $description = 'Download a whole backup from S3 or SFTP';

    protected $hidden = true;

    public function handle(Places $places, BackupSettings $settings, Restorer $restorer): int
    {
        try {
            [$key, $destinations] = $this->option('sheet')
                ? RecoverySheet::read((string) @file_get_contents((string) $this->option('sheet')))
                : [$settings->recoveryKey(), BackupDestination::orderByDesc('last_ok_at')->get()->all()];

            [$place, $manifest, $from] = $this->find($places, $destinations, fn (Place $place, string $name) => $place->manifest($name, $key));

            if ($this->option('look')) {
                $this->line('    '.$manifest->hub['url'].' as it was on '.Manifest::moment($manifest->name)->toDayDateTimeString().' UTC ('.$manifest->name.')');
                $this->line(sprintf('    %d %s and %d %s, %.1f MB, from %s', $repositories = count($manifest->repositories), Str::plural('repository', $repositories), $packages = count($manifest->packages), Str::plural('package', $packages), $manifest->size() / 1024 / 1024, $from));

                return self::SUCCESS;
            }

            $restorer->everything($place, $manifest, $key, rtrim((string) $this->argument('to'), '/'), fn (string $what) => $this->line('    '.$what));

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->components->error(Place::reason($e));

            return self::FAILURE;
        }
    }

    /**
     * The backup that was asked for, or the newest of all: the first
     * destination that answers is not always the one with the last backup.
     *
     * @param  list<BackupDestination>  $destinations
     * @param  callable(Place, string): Manifest  $read
     * @return array{Place, Manifest, string}
     */
    private function find(Places $places, array $destinations, callable $read): array
    {
        $wanted = (string) $this->option('destination');
        $destinations = array_filter($destinations, fn (BackupDestination $destination) => $wanted === '' || strcasecmp($destination->name, $wanted) === 0);

        if ($destinations === []) {
            throw new BackupException($wanted === '' ? 'This Hub knows no destination. Give the recovery sheet:  hub-admin restore offsite SHEET' : "There is no destination called {$wanted}.");
        }

        $found = null;
        $problems = [];

        foreach ($destinations as $destination) {
            try {
                $place = $places->open($destination);
                $name = $this->option('snapshot') ?: ($place->snapshots()[0] ?? throw new BackupException('there is no backup there.'));

                if ($found === null || $name > $found[1]->name) {
                    $found = [$place, $read($place, $name), $destination->name];
                }
            } catch (Throwable $e) {
                $problems[] = $destination->name.': '.Place::reason($e);
            }
        }

        foreach ($found === null ? [] : $problems as $problem) {
            $this->components->warn($problem);
        }

        return $found ?? throw new BackupException(implode(' ', $problems));
    }
}
