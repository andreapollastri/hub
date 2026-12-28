<?php

namespace App\Services\Backups;

use Illuminate\Support\Facades\File;

/**
 * A private directory to build and open zips in, gone when the work is done.
 */
final class Workshop
{
    private function __construct(public readonly string $path) {}

    /**
     * @template T
     *
     * @param  callable(self): T  $work
     * @return T
     */
    public static function use(callable $work): mixed
    {
        $base = (string) config('hub.backups.path');
        File::ensureDirectoryExists($base, 0700);

        $path = $base.'/work-'.bin2hex(random_bytes(6));
        File::makeDirectory($path, 0700);

        try {
            return $work(new self($path));
        } finally {
            File::deleteDirectory($path);
        }
    }

    /** What a process that was killed left behind. Only for the one that holds the lock of the backups. */
    public static function sweep(): void
    {
        foreach (glob(config('hub.backups.path').'/work-*') ?: [] as $old) {
            File::deleteDirectory($old);
        }
    }

    public function file(string $name): string
    {
        return $this->path.'/'.$name;
    }

    /** An empty directory of this name. */
    public function directory(string $name): string
    {
        File::deleteDirectory($this->path.'/'.$name);
        File::makeDirectory($this->path.'/'.$name, 0700);

        return $this->path.'/'.$name;
    }
}
