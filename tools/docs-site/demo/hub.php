<?php

/**
 * What the demo installation has in place of a server: backups that go to directories beside its database instead of
 * a bucket and an SFTP server, and what the updater of a server would have written down. The seed and the router both
 * start Hub through here.
 */

declare(strict_types=1);

use App\Services\Backups\Places;
use Illuminate\Foundation\Application;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;

$root = dirname(__DIR__, 3);
require_once $root.'/vendor/autoload.php';
/** @var Application $app */
$app = require $root.'/bootstrap/app.php';

$app->booted(static function (Application $app) use ($root): void {
    $demo = dirname((string) config('database.connections.sqlite.database'));
    config([
        'hub.backups.path' => $demo.'/backups',
        'hub.server.admin' => $root.'/installer/hub-admin',
        'hub.server.update_state' => $demo.'/update-state.json',
    ]);
    $app->bind(Places::class, DemoPlaces::class);
});

class DemoPlaces extends Places
{
    /** @param array<string, mixed> $config */
    protected function filesystem(string $driver, array $config, bool $patient): Filesystem
    {
        return new Filesystem(new LocalFilesystemAdapter(dirname((string) config('database.connections.sqlite.database')).'/elsewhere/'.$driver));
    }
}

return $app;
