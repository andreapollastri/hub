<?php

namespace App\Services\Backups;

use App\Enums\AuditAction;
use App\Models\BackupRun;
use App\Models\Package;
use App\Models\Project;
use App\Models\Repository;
use App\Services\Audit\AuditLog;
use App\Services\Git\GitRepository;
use App\Services\Packages\Composer\ComposerPackages;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PDO;

/**
 * Brings things back from a backup: one repository into the Hub that runs,
 * or everything into a directory from which hub-admin restores a server.
 */
class Restorer
{
    /** Bring the repository back as a new one, beside whatever is there. */
    public const COPY = 'copy';

    /** Make the repository what it was. */
    public const REPLACE = 'replace';

    /** The settings that follow a Hub to another server. The others belong to the server. */
    private const ENVIRONMENT = '/^(APP_KEY|MAIL_[A-Z_]+|HUB_REGISTRATION|HUB_REQUIRE_TWO_FACTOR|HUB_AUDIT_DAYS|HUB_WEBHOOKS_ALLOW_PRIVATE|HUB_PACKAGES_GITHUB_TOKEN)=/';

    public function __construct(
        private readonly Places $places,
        private readonly BackupSettings $settings,
        private readonly AuditLog $audit,
        private readonly ComposerPackages $composer,
    ) {}

    public function repository(BackupRun $run): void
    {
        $key = $this->settings->recoveryKey();
        $place = $this->places->open($run->destination);
        $file = $place->manifest((string) $run->snapshot, $key)->repository((string) $run->options['repository']) ?? throw new BackupException('The repository is not in this backup.');
        $run->progress(0, 2, 'Downloading '.$file['name']);

        Workshop::use(function (Workshop $workshop) use ($run, $key, $place, $file) {
            [$about, $bundle] = $this->unpack($place, $key, $file, $workshop);
            $run->progress(1, message: 'Restoring '.$file['name']);

            $repository = $run->options['mode'] === self::REPLACE
                ? $this->replace($run, $about, $bundle)
                : $this->copy($run, $about, $bundle);

            $saved = Manifest::moment((string) $file['saved_at'])->toDayDateTimeString().' UTC';
            $this->audit->record(AuditAction::RepositoryRestored, $run->user, $repository, 'As it was in the backup '.$run->snapshot);
            rescue(fn () => $this->composer->pushed($repository));

            $run->progress(2);
            $run->forceFill(['status' => BackupRun::OK, 'size' => $file['size'], 'message' => $run->options['mode'] === self::REPLACE
                ? "{$repository->fullName()} is what it was on {$saved}. What was there before is under refs/hub/{$this->keptAs($run)}."
                : "{$file['name']} is back as {$repository->fullName()}, as it was on {$saved}."])->save();
        });
    }

    /** @param array<string, mixed> $about */
    private function copy(BackupRun $run, array $about, ?string $bundle): Repository
    {
        $project = Project::find($run->options['project'] ?? null) ?? Project::firstWhere('slug', $about['project']) ?? throw new BackupException('Choose a project to put the repository in: '.$about['project'].' is not there any more.');
        $slug = $about['repository'];

        for ($n = 1; $project->repositories()->where('slug', $slug)->exists(); $n++) {
            $slug = Str::limit($about['repository'], 90, '').'-restored'.($n > 1 ? '-'.$n : '');
        }

        $repository = $project->repositories()->make([
            'name' => $slug === $about['repository'] ? $about['repository_name'] : $about['repository_name'].' (restored'.($n > 2 ? ' '.($n - 1) : '').')',
            'slug' => $slug,
            'description' => $about['description'],
            'default_branch' => $about['default_branch'],
        ]);
        $repository->storage_key = (string) Str::ulid();
        $this->build($repository->storagePath(), $about, $bundle);
        $repository->pushed_at = $bundle === null ? null : now();
        $repository->save();

        return $repository;
    }

    /** @param array<string, mixed> $about */
    private function replace(BackupRun $run, array $about, ?string $bundle): Repository
    {
        $repository = Repository::firstWhere('storage_key', $about['storage_key']) ?? throw new BackupException('The repository is not in Hub any more: restore it as a new one.');

        if ($bundle === null) {
            throw new BackupException('Nobody had pushed to it at the time: there is nothing to go back to.');
        }

        $git = $repository->git()->exists() ? $repository->git() : GitRepository::init($repository->storagePath(), $about['default_branch']);
        $before = $git->refs();
        $git->restore($bundle, $about['default_branch'], $this->keptAs($run));
        $this->compare($git, $about);
        $repository->forceFill(['pushed_at' => now(), 'default_branch' => $git->headBranch() ?? $repository->default_branch])->save();

        // In the security log, but no pipeline and no webhook: going back is not a reason to deploy
        $this->audit->pushed($repository, $run->user, $before, $git->refs());

        return $repository;
    }

    /** Where the branches of before are kept, in the repository itself. */
    private function keptAs(BackupRun $run): string
    {
        return 'before-restore/'.$run->started_at->copy()->utc()->format('Ymd-His');
    }

    /** @param array<string, mixed> $about */
    private function build(string $path, array $about, ?string $bundle): void
    {
        $git = GitRepository::init($path, $about['default_branch']);

        try {
            if ($bundle !== null) {
                $git->restore($bundle, $about['default_branch']);
            }

            $this->compare($git, $about);
        } catch (\Throwable $e) {
            File::deleteDirectory($path);
            throw $e;
        }
    }

    /** @param array<string, mixed> $about */
    private function compare(GitRepository $git, array $about): void
    {
        $refs = (array) $about['refs'];
        ksort($refs);

        if ($git->heads() !== $refs) {
            throw new BackupException('The branches that came out of the backup are not the ones that went in.');
        }
    }

    /**
     * @param  array<string, mixed>  $file
     * @return array{array<string, mixed>, string|null} what repository.json says, and the bundle
     */
    private function unpack(Place $place, RecoveryKey $key, array $file, Workshop $workshop): array
    {
        $zip = $workshop->file('item.zip');
        $place->get($file, $zip);
        $directory = $workshop->directory('item');
        $names = (new Sealer($key))->open($zip, $directory);
        File::delete($zip);

        return [
            json_decode((string) file_get_contents($directory.'/repository.json'), true, flags: JSON_THROW_ON_ERROR),
            in_array('repository.bundle', $names, true) ? $directory.'/repository.bundle' : null,
        ];
    }

    /**
     * Everything of a backup, laid out as a server keeps it: the database,
     * the repositories, the packages, and the settings that come along.
     *
     * @param  callable(string): void  $say
     */
    public function everything(Place $place, Manifest $manifest, RecoveryKey $key, string $to, callable $say): void
    {
        File::ensureDirectoryExists($to, 0700);

        // Every zip becomes a directory of about its size, one of them at a time is there twice
        if (disk_free_space($to) < 1.2 * $manifest->size() + 2 * max(array_column($manifest->files(), 'size'))) {
            throw new BackupException(sprintf('There is no room for it: the backup is %.1f GB, and %.1f GB are free.', $manifest->size() / 1024 ** 3, disk_free_space($to) / 1024 ** 3));
        }

        config(['hub.backups.path' => $to.'/work', 'hub.repositories_path' => $to.'/repositories', 'hub.packages.path' => $to.'/packages']);
        File::ensureDirectoryExists($to.'/repositories', 0750);

        Workshop::use(function (Workshop $workshop) use ($place, $manifest, $key, $to, $say) {
            $say('The projects, the people and the database');
            $place->get($manifest->archive, $workshop->file('hub.zip'));
            $hub = $workshop->directory('hub');
            (new Sealer($key))->open($workshop->file('hub.zip'), $hub);
            $this->checkDatabase($hub.'/database.sqlite');
            $this->checkVersion($hub.'/database.sqlite', $manifest);
            rename($hub.'/database.sqlite', $to.'/database.sqlite');
            file_put_contents($to.'/env', implode('', array_filter(file($hub.'/env.txt') ?: [], fn (string $line) => preg_match(self::ENVIRONMENT, $line) === 1)));

            foreach ($manifest->repositories as $n => $file) {
                $say(sprintf('%s (%d of %d)', $file['name'], $n + 1, count($manifest->repositories)));
                [$about, $bundle] = $this->unpack($place, $key, $file, $workshop);
                $repository = new Repository;
                $repository->storage_key = $about['storage_key'];
                $this->build($repository->storagePath(), $about, $bundle);
            }

            foreach ($manifest->packages as $file) {
                $say('The package '.$file['name']);
                $zip = $workshop->file('item.zip');
                $place->get($file, $zip);
                $directory = $workshop->directory('item');
                (new Sealer($key))->open($zip, $directory);
                $target = (new Package(['ecosystem' => $file['ecosystem'], 'name' => $file['package']]))->directory();
                File::ensureDirectoryExists(dirname($target), 0750);
                rename($directory.'/files', $target);
            }

            // hub-admin adds these packages to the mirrored ones that are there, instead of replacing them
            if (! $manifest->mirrors) {
                touch($to.'/packages-are-partial');
            }
        });

        File::deleteDirectory($to.'/work');
    }

    /**
     * A rehearsal: the zip of Hub and one repository are fetched and opened
     * as if the server were gone. Every time it is the turn of another one.
     */
    public function rehearse(BackupRun $run): void
    {
        $key = $this->settings->recoveryKey();
        $place = $this->places->open($run->destination);
        $name = $place->snapshots()[0] ?? throw new BackupException('There is no backup there yet.');
        $manifest = $place->manifest($name, $key);
        $run->forceFill(['snapshot' => $name])->save();
        $run->progress(0, 2, 'Opening the zip of Hub');

        Workshop::use(function (Workshop $workshop) use ($run, $place, $manifest, $key) {
            $place->get($manifest->archive, $workshop->file('hub.zip'));
            (new Sealer($key))->open($workshop->file('hub.zip'), $workshop->directory('hub'));
            $this->checkDatabase($workshop->file('hub/database.sqlite'));
            $missing = array_diff_key(array_column($manifest->files(), 'size', 'path'), $place->sizes('repositories') + $place->sizes('packages') + $place->sizes('snapshots'));

            if ($missing !== []) {
                throw new BackupException(count($missing).' of the zips of the last backup are gone from there, '.array_key_first($missing).' first.');
            }

            $repositories = $manifest->repositories;
            $tried = 'the database';

            if ($repositories !== []) {
                $last = BackupRun::where('backup_destination_id', $run->backup_destination_id)->where('kind', BackupRun::TEST)->whereKeyNot($run->id)->latest('id')->first()?->options['repository'] ?? null;
                $at = array_search($last, array_column($repositories, 'key'), true);
                $file = $repositories[$at === false ? 0 : ($at + 1) % count($repositories)];
                $run->forceFill(['options' => ['repository' => $file['key']]]);
                $run->progress(1, message: 'Restoring '.$file['name']);
                [$about, $bundle] = $this->unpack($place, $key, $file, $workshop);
                $this->build($workshop->file('rehearsal.git'), $about, $bundle);
                $tried .= ' and '.$file['name'];
            }

            $run->progress(2);
            $run->forceFill(['status' => BackupRun::OK, 'message' => ucfirst($tried).' came back whole.'])->save();
        });
    }

    /** An older database is brought up to date after the restore. A newer one is not something this Hub can read. */
    private function checkVersion(string $file, Manifest $manifest): void
    {
        $theirs = (new PDO('sqlite:'.$file))->query('SELECT migration FROM migrations')->fetchAll(PDO::FETCH_COLUMN);
        $ours = array_map(fn (string $path) => basename($path, '.php'), glob(database_path('migrations/*.php')) ?: []);

        if (array_diff($theirs, $ours) !== []) {
            throw new BackupException('This backup was made by a newer Hub'.($manifest->hub['version'] ? ' ('.$manifest->hub['version'].')' : '').': run  hub-admin update  here first, on the same channel.');
        }
    }

    private function checkDatabase(string $file): void
    {
        $answer = is_file($file) ? rescue(fn () => (new PDO('sqlite:'.$file))->query('PRAGMA integrity_check')->fetchColumn(), report: false) : null;

        if ($answer !== 'ok') {
            throw new BackupException('The database of this backup is damaged.');
        }
    }
}
