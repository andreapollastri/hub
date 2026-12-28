<?php

use App\Http\Controllers\GitHttpController;
use Illuminate\Support\Facades\Route;

/*
| Git over HTTPS, served under /git. These routes run without sessions,
| cookies or CSRF checks: every request carries an access token.
|
|   git clone https://hub.example.com/git/<project>/<repository>.git
*/

Route::where(['project' => '[A-Za-z0-9._-]+', 'repository' => '[A-Za-z0-9._-]+\.git'])->group(function () {
    Route::get('{project}/{repository}/info/refs', [GitHttpController::class, 'refs']);
    Route::post('{project}/{repository}/git-upload-pack', [GitHttpController::class, 'uploadPack']);
    Route::post('{project}/{repository}/git-receive-pack', [GitHttpController::class, 'receivePack']);
});
