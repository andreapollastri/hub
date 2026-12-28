<?php

namespace Tests\Concerns;

use App\Models\BackupDestination;
use App\Models\BackupRun;
use App\Services\Backups\BackupSettings;
use App\Services\Backups\Place;
use App\Services\Backups\Places;
use App\Services\Backups\Worker;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;

/**
 * A database in a file, because a backup copies one, and destinations that
 * are directories of this machine.
 */
trait WithBackups
{
    protected string $box;

    protected function setUpBackups(): void
    {
        $this->box = sys_get_temp_dir().'/hub-backup-tests-'.bin2hex(random_bytes(6));
        File::makeDirectory($this->box);
        touch($this->box.'/database.sqlite');

        config([
            'database.connections.sqlite.database' => $this->box.'/database.sqlite',
            'hub.backups.path' => $this->box.'/work',
            'hub.packages.path' => $this->box.'/packages',
        ]);
        DB::purge('sqlite');
        Artisan::call('migrate');

        $this->app->bind(Places::class, fn ($app) => new class($app->make(BackupSettings::class), $this->box) extends Places
        {
            public function __construct(BackupSettings $settings, private readonly string $box)
            {
                parent::__construct($settings);
            }

            public function open(BackupDestination $destination, bool $patient = true): Place
            {
                return parent::open($destination, false);
            }

            protected function filesystem(string $driver, array $config, bool $patient): Filesystem
            {
                if (($config['secret'] ?? $config['password'] ?? '') === 'wrong') {
                    throw new \RuntimeException('Access denied.');
                }

                return new Filesystem(new LocalFilesystemAdapter($this->box.'/remote/'.$config['path']));
            }

            public function hostKey(string $host, int $port): string
            {
                return 'SHA256:'.$host;
            }
        });
    }

    protected function tearDownBackups(): void
    {
        DB::purge('sqlite');
        File::deleteDirectory($this->box);
    }

    protected function destination(string $path = 'hub', string $name = 'Bucket'): BackupDestination
    {
        return BackupDestination::create(['name' => $name, 'driver' => 's3', 'config' => [
            'endpoint' => 'https://s3.example.com', 'region' => 'eu-central-1', 'bucket' => 'backups', 'path' => $path, 'key' => 'AKIA', 'secret' => 'very-secret',
        ]]);
    }

    protected function backUp(BackupDestination $destination): BackupRun
    {
        return $this->perform($destination, BackupRun::BACKUP);
    }

    /** @param array<string, mixed>|null $options */
    protected function perform(BackupDestination $destination, string $kind, ?string $snapshot = null, ?array $options = null): BackupRun
    {
        $run = app(Worker::class)->queue($destination, $kind, null, $snapshot, $options);
        app(Worker::class)->work(fn () => null);

        return $run->refresh();
    }

    /** @return list<string> */
    protected function remote(string $directory = 'hub'): array
    {
        $path = $this->box.'/remote/'.$directory;

        return is_dir($path) ? array_values(array_map(fn ($file) => $file->getRelativePathname(), File::allFiles($path))) : [];
    }
}
