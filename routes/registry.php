<?php

use App\Http\Controllers\Registry\ComposerController;
use App\Http\Controllers\Registry\NpmController;
use App\Http\Middleware\AuthenticateRegistry;
use Illuminate\Support\Facades\Route;

/*
| The package registry: a Composer repository under /composer and an npm
| registry under /npm. Like Git over HTTPS, these routes run without
| sessions, cookies or CSRF checks: every request carries an access token.
|
|   composer config repositories.hub composer https://hub.example.com/composer
|   npm config set registry https://hub.example.com/npm/
*/

Route::prefix('composer')->middleware(AuthenticateRegistry::class.':composer')->group(function () {
    Route::get('packages.json', [ComposerController::class, 'root']);
    Route::get('p2/{vendor}/{package}.json', [ComposerController::class, 'metadata'])->where(['vendor' => '[^/]+', 'package' => '[^/]+']);
    Route::get('dist/{vendor}/{package}/{reference}/{version}.zip', [ComposerController::class, 'dist'])
        ->where(['vendor' => '[^/]+', 'package' => '[^/]+', 'reference' => '[A-Za-z0-9._-]+', 'version' => '.+']);
    Route::match(['get', 'post'], 'advisories', [ComposerController::class, 'advisories']);
});

// A scoped name arrives as "@scope%2fname" from npm and as "@scope/name" from other clients.
$name = '(@[^/]+/)?[^/@][^/]*';

Route::prefix('npm')->middleware(AuthenticateRegistry::class.':npm')->group(function () use ($name) {
    Route::get('-/ping', [NpmController::class, 'ping']);
    Route::get('-/whoami', [NpmController::class, 'whoami']);
    Route::post('-/npm/v1/security/advisories/bulk', [NpmController::class, 'audit']);
    Route::put('-/projects/{project}/{name}', [NpmController::class, 'publishInto'])->where(['project' => '[A-Za-z0-9._-]+', 'name' => $name]);
    Route::get('{name}/-/{file}', [NpmController::class, 'tarball'])->where(['name' => $name, 'file' => '[^/]+\.tgz']);
    Route::get('{name}', [NpmController::class, 'document'])->where('name', $name);
    Route::put('{name}', [NpmController::class, 'publish'])->where('name', $name);
});
