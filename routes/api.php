<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\DeployTokenController;
use App\Http\Controllers\Api\PipelineController;
use App\Http\Controllers\Api\ProjectController;
use App\Http\Controllers\Api\RepositoryController;
use App\Http\Controllers\Api\WebhookController;
use Illuminate\Support\Facades\Route;

/*
 * The API, under /api/v1: see docs/api.md. bootstrap/app.php asks every
 * request for a token before anything else here is looked at.
 */

Route::name('api.')->group(function () {
    Route::get('user', AccountController::class)->name('user');

    Route::get('projects', [ProjectController::class, 'index'])->name('projects.index');
    Route::post('projects', [ProjectController::class, 'store'])->name('projects.store');
    Route::get('projects/{project}', [ProjectController::class, 'show'])->name('projects.show');
    Route::get('projects/{project}/repositories', [RepositoryController::class, 'ofProject'])->name('projects.repositories');
    Route::post('projects/{project}/repositories', [RepositoryController::class, 'store'])->name('repositories.store');

    Route::get('repositories', [RepositoryController::class, 'index'])->name('repositories.index');

    Route::scopeBindings()->prefix('repositories/{project}/{repository}')->group(function () {
        Route::get('/', [RepositoryController::class, 'show'])->name('repositories.show');
        Route::get('branches', [RepositoryController::class, 'branches'])->name('repositories.branches');
        Route::get('tags', [RepositoryController::class, 'tags'])->name('repositories.tags');
        Route::get('commits', [RepositoryController::class, 'commits'])->name('repositories.commits');

        Route::get('pipelines', [PipelineController::class, 'index'])->name('pipelines.index');
        Route::post('pipelines', [PipelineController::class, 'store'])->name('pipelines.store');
        Route::get('pipelines/{number}', [PipelineController::class, 'show'])->whereNumber('number')->name('pipelines.show');
        Route::get('pipelines/{number}/steps/{step}/log', [PipelineController::class, 'log'])->whereNumber(['number', 'step'])->name('pipelines.log');
        Route::get('pipelines/{number}/artifacts/{artifact}', [PipelineController::class, 'artifact'])->whereNumber(['number', 'artifact'])->name('pipelines.artifact');
        Route::post('pipelines/{number}/cancel', [PipelineController::class, 'cancel'])->whereNumber('number')->name('pipelines.cancel');
        Route::post('pipelines/{number}/rerun', [PipelineController::class, 'rerun'])->whereNumber('number')->name('pipelines.rerun');

        Route::get('deploy-tokens', [DeployTokenController::class, 'index'])->name('deploy-tokens.index');
        Route::post('deploy-tokens', [DeployTokenController::class, 'store'])->name('deploy-tokens.store');
        Route::delete('deploy-tokens/{token}', [DeployTokenController::class, 'destroy'])->whereNumber('token')->name('deploy-tokens.destroy');

        Route::get('webhooks', [WebhookController::class, 'index'])->name('webhooks.index');
        Route::post('webhooks', [WebhookController::class, 'store'])->name('webhooks.store');
        Route::delete('webhooks/{webhook}', [WebhookController::class, 'destroy'])->whereNumber('webhook')->name('webhooks.destroy');
        Route::post('webhooks/{webhook}/ping', [WebhookController::class, 'ping'])->whereNumber('webhook')->name('webhooks.ping');
    });
});
