<?php

namespace App\Services\Backups;

use App\Models\BackupRun;
use App\Models\Package;
use App\Models\Project;
use App\Models\Repository;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use League\Flysystem\FilesystemException;
use PDO;
use Throwable;

/**
 * Makes one backup at one destination: a zip for every repository that
 * changed since the last one, a zip for every package, and the zip of Hub
 * itself with the projects, the people and the database.
 */
class BackupMaker
{
    /** Tables whose rows are of no use on the day of a restore, or would sign strangers in. */
    private const LEFT_OUT = ['sessions', 'password_reset_tokens', 'cache', 'cache_locks', 'jobs', 'job_batches'];

    public function __construct(private readonly Places $places, private readonly BackupSettings $settings) {}

    public function make(BackupRun $run): void
    {
        $key = $this->settings->recoveryKey();
        $place = $this->places->open($run->destination);
        $place->claim($this->settings->hubId(), url('/'));

        Workshop::use(function (Workshop $workshop) use ($run, $key, $place) {
            $name = $this->freeName($place);
            $run->forceFill(['snapshot' => $name])->save();
            $sealer = new Sealer($key);

            // The database first: every repository it knows about is then at least as new as it says
            $this->copyDatabase($workshop->file('database.sqlite'));

            $last = $this->last($place, $key);
            $there = $place->sizes('repositories') + $place->sizes('packages');
            $repositories = Repository::with('project')->orderBy('id')->get()->sortBy(fn (Repository $repository) => $repository->fullName());
            $packages = $this->packages();
            $run->progress(0, $repositories->count() + $packages->count() + 1, 'Looking for what changed');

            $problems = [];
            $saved = ['repositories' => [], 'packages' => []];
            $done = 0;

            foreach (['repositories' => $repositories, 'packages' => $packages] as $kind => $things) {
                foreach ($things as $thing) {
                    [$facts, $fingerprint, $build] = $thing instanceof Repository ? $this->repository($thing, $key) : $this->package($thing, $key);
                    $before = collect($last?->{$kind} ?? [])->firstWhere('key', $facts['key']);
                    $kept = $before !== null && ($there[$before['path']] ?? null) === $before['size'];

                    if ($kept && $fingerprint !== null && $before['fingerprint'] === $fingerprint) {
                        $saved[$kind][] = $facts + $before;
                    } else {
                        $run->progress($done, message: 'Saving '.$facts['name']);

                        try {
                            $zip = $workshop->file('item.zip');
                            $fingerprint = $build($sealer, $workshop, $zip);
                            $file = $place->put($facts['directory'].'/'.$name.'-'.substr($fingerprint, 0, 8).'.zip', $zip);
                            $run->increment('uploaded', $file['size']);
                            $saved[$kind][] = $facts + $file + ['fingerprint' => $fingerprint, 'saved_at' => $name];
                        } catch (FilesystemException $e) {
                            // The destination, not the repository: there is no point in going on
                            throw $e;
                        } catch (Throwable $e) {
                            // One broken repository must not leave the others without a backup, and its last good copy stays
                            $problems[] = $facts['name'].' was not saved: '.Place::reason($e).($kept ? ' The copy of '.Manifest::moment($before['saved_at'])->toDateString().' is kept.' : '');

                            if ($kept) {
                                $saved[$kind][] = $before;
                            }
                        } finally {
                            File::delete($workshop->file('item.zip'));
                        }
                    }

                    $run->progress(++$done);
                }
            }

            $run->progress($done, message: 'Saving the projects, the people and the database');
            $zip = $workshop->file('hub.zip');
            $sealer->seal($zip, [
                'README.txt' => $this->text('hub'),
                'projects.json' => $this->json($this->mapping($saved['repositories'], $saved['packages'])),
                'env.txt' => (string) @file_get_contents(app()->environmentFilePath()),
            ], ['database.sqlite' => $workshop->file('database.sqlite')]);
            $archive = $place->put("snapshots/{$name}/hub.zip", $zip);
            $run->increment('uploaded', $archive['size']);

            $manifest = new Manifest(
                $name,
                ['id' => $this->settings->hubId(), 'url' => url('/'), 'version' => is_file(base_path('VERSION')) ? trim((string) file_get_contents(base_path('VERSION'))) : null],
                $key->id(),
                $this->settings->mirrors(),
                $archive,
                array_map(fn (array $row) => collect($row)->except('directory')->all(), $saved['repositories']),
                array_map(fn (array $row) => collect($row)->except('directory')->all(), $saved['packages']),
                $problems,
            );

            $place->write('README.txt', $this->text('place'));
            // Last: a backup without its manifest is one that was cut short
            $place->write("snapshots/{$name}/manifest.json", $manifest->encode($key));
            $run->progress($done + 1);

            $problems = [...$problems, ...$this->prune($place, $key)];
            $uploaded = $run->uploaded;
            $run->forceFill([
                'status' => $problems === [] ? BackupRun::OK : BackupRun::WARNING,
                'size' => $manifest->size(),
                'message' => $problems === [] ? null : implode("\n", $problems),
                'uploaded' => $uploaded,
            ])->save();
        });
    }

    /**
     * Two backups in the same second would share a directory.
     */
    private function freeName(Place $place): string
    {
        $taken = $place->snapshots();
        $moment = now();

        while (in_array(Manifest::nameFor($moment), $taken, true)) {
            $moment = $moment->addSecond();
        }

        return Manifest::nameFor($moment);
    }

    /** The last backup there that can be read: what has not changed since is not sent again. */
    private function last(Place $place, RecoveryKey $key): ?Manifest
    {
        foreach (array_slice($place->snapshots(), 0, 3) as $name) {
            try {
                return $place->manifest($name, $key);
            } catch (BackupException) {
                continue;
            }
        }

        return null;
    }

    /**
     * @return array{array<string, mixed>, string|null, callable(Sealer, Workshop, string): string} what to write in the
     *                                                                                              manifest, the fingerprint of what is on disk now, and how to make the zip
     */
    private function repository(Repository $repository, RecoveryKey $key): array
    {
        $git = $repository->git();
        $about = [
            'project' => $repository->project->slug,
            'project_name' => $repository->project->name,
            'repository' => $repository->slug,
            'repository_name' => $repository->name,
            'description' => $repository->description,
            'default_branch' => $repository->default_branch,
            'storage_key' => $repository->storage_key,
        ];
        $print = fn (array $heads) => hash('sha256', $this->json([Manifest::FORMAT, $key->id(), $about, $heads]));

        try {
            $heads = $git->exists() ? $git->heads() : null;
        } catch (Throwable) {
            $heads = null;
        }

        $facts = [
            'key' => $repository->storage_key,
            'name' => $repository->fullName(),
            'project' => $repository->project->slug,
            'default_branch' => $repository->default_branch,
            'branches' => count(array_filter(array_keys($heads ?? []), fn (string $ref) => str_starts_with($ref, 'refs/heads/'))),
            'directory' => 'repositories/'.$repository->project->slug.'/'.$repository->slug,
        ];

        $build = function (Sealer $sealer, Workshop $workshop, string $zip) use ($git, $about, $heads, $print) {
            if ($heads === null) {
                throw new BackupException($git->exists() ? 'Git cannot read it.' : 'its directory is missing from the server.');
            }

            // A repository nobody pushed to has nothing to bundle
            $bundle = $workshop->file('repository.bundle');
            $files = [];

            if ($heads !== []) {
                $heads = $git->bundle($bundle);
                $files['repository.bundle'] = $bundle;
            }

            try {
                $sealer->seal($zip, ['README.txt' => $this->text('repository'), 'repository.json' => $this->json($about + ['refs' => (object) $heads])], $files);
            } finally {
                File::delete($bundle);
            }

            return $print($heads);
        };

        return [$facts, $heads === null ? null : $print($heads), $build];
    }

    /** @return array{array<string, mixed>, string, callable(Sealer, Workshop, string): string} */
    private function package(Package $package, RecoveryKey $key): array
    {
        $files = $this->filesOf($package);
        $print = fn (array $files) => hash('sha256', $this->json([Manifest::FORMAT, $key->id(), $package->ecosystem->value, $package->name, array_map(
            fn (string $path) => [@filesize($path), $package->isPrivate() ? 0 : @filemtime($path)],
            $files,
        )]));

        return [[
            'key' => $package->ecosystem->value.':'.$package->name,
            'name' => $package->name,
            'ecosystem' => $package->ecosystem->value,
            'package' => $package->name,
            'kind' => $package->kind,
            'directory' => 'packages/'.$package->ecosystem->value.'/'.$package->name,
        ], $print($files), function (Sealer $sealer, Workshop $workshop, string $zip) use ($package, $files, $print) {
            $fingerprint = $print($files);
            $sealer->seal($zip, ['package.json' => $this->json(['ecosystem' => $package->ecosystem->value, 'name' => $package->name, 'kind' => $package->kind])],
                collect($files)->mapWithKeys(fn (string $path, string $name) => ['files/'.$name => $path])->all());

            return $fingerprint;
        }];
    }

    /**
     * The packages that have files of their own. A Composer package made here
     * has none: it is its repository. A mirrored one can be fetched again, so
     * it is saved only when somebody asks for that.
     *
     * @return Collection<int, Package>
     */
    private function packages(): Collection
    {
        return Package::query()
            ->when(! $this->settings->mirrors(), fn ($packages) => $packages->where('kind', Package::PRIVATE))
            ->orderBy('ecosystem')->orderBy('name')->get()->toBase()
            ->filter(fn (Package $package) => $this->filesOf($package) !== [])
            ->values();
    }

    /** @return array<string, string> paths by name, without the documents Hub makes again by itself */
    private function filesOf(Package $package): array
    {
        $directory = $package->directory();
        $files = [];

        foreach (is_dir($directory) ? File::allFiles($directory) : [] as $file) {
            if (! str_starts_with($file->getFilename(), 'client')) {
                $files[$file->getRelativePathname()] = $file->getPathname();
            }
        }

        ksort($files);

        return $files;
    }

    /**
     * Who works on what, for people and for a day without Hub: everything
     * here is in the database too.
     *
     * @param  list<array<string, mixed>>  $repositories
     * @param  list<array<string, mixed>>  $packages
     * @return array<string, mixed>
     */
    private function mapping(array $repositories, array $packages): array
    {
        $files = array_column($repositories, null, 'key');

        return [
            'hub' => url('/'),
            'projects' => Project::with(['members', 'repositories'])->orderBy('slug')->get()->map(fn (Project $project) => [
                'name' => $project->name,
                'slug' => $project->slug,
                'description' => $project->description,
                'stack' => $project->stack->value,
                'members' => $project->members->sortBy('email')->map(fn (User $user) => ['email' => $user->email, 'role' => $user->pivot->role])->values(),
                'repositories' => $project->repositories->sortBy('slug')->map(fn (Repository $repository) => [
                    'name' => $repository->name,
                    'slug' => $repository->slug,
                    'description' => $repository->description,
                    'default_branch' => $repository->default_branch,
                    'zip' => $files[$repository->storage_key]['path'] ?? null,
                    'sha256' => $files[$repository->storage_key]['sha256'] ?? null,
                ])->values(),
            ]),
            'people' => User::orderBy('email')->get()->map(fn (User $user) => ['name' => $user->name, 'email' => $user->email, 'administrator' => $user->isAdmin()]),
            'packages' => array_map(fn (array $package) => ['ecosystem' => $package['ecosystem'], 'name' => $package['package'], 'kind' => $package['kind'], 'zip' => $package['path'], 'sha256' => $package['sha256']], $packages),
        ];
    }

    /** A consistent copy of the database while people use it, without what must not come back. */
    private function copyDatabase(string $to): void
    {
        $connection = DB::connection();
        $file = $connection->getConfig('database');

        if ($connection->getDriverName() !== 'sqlite' || ! is_file((string) $file)) {
            throw new BackupException('Hub saves its database when it is an SQLite file, as the installer sets it up. This one is not: back it up with the tools of its own kind.');
        }

        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 60];
        (new PDO('sqlite:'.$file, null, null, $options))->prepare('VACUUM INTO ?')->execute([$to]);
        chmod($to, 0600);

        $copy = new PDO('sqlite:'.$to, null, null, $options);

        if ($copy->query('PRAGMA quick_check')->fetchColumn() !== 'ok') {
            throw new BackupException('The database is damaged: its check does not pass.');
        }

        $tables = $copy->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);

        foreach (array_intersect(self::LEFT_OUT, $tables) as $table) {
            $copy->exec('DELETE FROM "'.$table.'"');
        }

        $copy->exec("DELETE FROM backup_runs WHERE status IN ('queued', 'running')");
        $copy->exec('VACUUM');
    }

    /**
     * Delete the backups that are too old, then every zip no remaining one
     * needs. When one of those cannot be read nothing of it can be known, so
     * no zip is deleted.
     *
     * @return list<string> problems
     */
    private function prune(Place $place, RecoveryKey $key): array
    {
        try {
            $names = $place->snapshots();
            $keep = $this->settings->retention()->keep($names);

            foreach (array_diff($names, $keep) as $old) {
                $place->deleteDirectory('snapshots/'.$old);
            }

            $needed = [];

            foreach ($keep as $name) {
                $needed += array_flip(array_column($place->manifest($name, $key)->files(), 'path'));
            }

            // The ones that were cut short, too: they have no manifest
            foreach (array_keys($place->sizes('repositories') + $place->sizes('packages') + $place->sizes('snapshots')) as $path) {
                if (! isset($needed[$path]) && ! str_ends_with($path, '/manifest.json')) {
                    $place->delete($path);
                }
            }

            return [];
        } catch (FilesystemException|BackupException $e) {
            return ['The backup is done, but the old ones could not be cleaned up: '.Place::reason($e)];
        }
    }

    private function text(string $name): string
    {
        return Str::replace(':hub', url('/'), (string) file_get_contents(resource_path('backups/'.$name.'.txt')));
    }

    private function json(mixed $data): string
    {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
    }
}
