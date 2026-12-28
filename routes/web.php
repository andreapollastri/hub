<?php

use App\Http\Controllers\ProjectController;
use App\Http\Controllers\RepositoryController;
use App\Http\Controllers\RepositoryFileController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => to_route('projects.index'))->name('home');

Route::middleware(['auth'])->group(function () {
    Route::get('dashboard', fn () => to_route('projects.index'))->name('dashboard');

    Route::get('projects', [ProjectController::class, 'index'])->name('projects.index');
    Route::post('projects', [ProjectController::class, 'store'])->name('projects.store');
    Route::get('projects/{project}', [ProjectController::class, 'show'])->name('projects.show');
    Route::post('projects/{project}/repositories', [RepositoryController::class, 'store'])->name('repositories.store');

    // Paths below carry a revision followed by a file path, for example
    // "tree/feature/login/app/Models". Both parts may contain slashes.
    Route::scopeBindings()->prefix('projects/{project}/{repository}')->group(function () {
        Route::get('/', [RepositoryController::class, 'show'])->name('repositories.show');
        Route::get('tree/{path}', [RepositoryController::class, 'show'])->where('path', '.*')->name('repositories.tree');
        Route::get('blob/{path}', [RepositoryController::class, 'blob'])->where('path', '.*')->name('repositories.blob');
        Route::get('archive/{ref}.zip', [RepositoryController::class, 'archive'])->where('ref', '.*')->name('repositories.archive');
        Route::get('edit/{path}', [RepositoryFileController::class, 'edit'])->where('path', '.*')->name('repositories.edit');
        Route::put('edit/{path}', [RepositoryFileController::class, 'update'])->where('path', '.*')->name('repositories.update');
    });
});

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';
