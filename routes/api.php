<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\DeployTokenController;
use App\Http\Controllers\Api\RepositoryController;
use App\Http\Controllers\Api\WebhookController;
use Illuminate\Support\Facades\Route;

/*
| The API, served under /api/v1. Every request carries an access token made
| for the API, and gets the rights its owner has in each project.
|
|   curl -H "Authorization: Bearer hub_pat_…" https://hub.example.com/api/v1/repositories
*/

Route::get('user', [AccountController::class, 'user']);
Route::get('projects', [AccountController::class, 'projects']);
Route::get('repositories', [RepositoryController::class, 'index']);

Route::scopeBindings()->prefix('repositories/{project}/{repository}')->group(function () {
    Route::get('/', [RepositoryController::class, 'show']);
    Route::get('branches', [RepositoryController::class, 'branches']);
    Route::get('pipelines', [RepositoryController::class, 'pipelines']);

    Route::get('deploy-tokens', [DeployTokenController::class, 'index']);
    Route::post('deploy-tokens', [DeployTokenController::class, 'store']);
    Route::delete('deploy-tokens/{token}', [DeployTokenController::class, 'destroy'])->whereNumber('token');

    Route::get('webhooks', [WebhookController::class, 'index']);
    Route::post('webhooks', [WebhookController::class, 'store']);
    Route::delete('webhooks/{webhook}', [WebhookController::class, 'destroy'])->whereNumber('webhook');
    Route::post('webhooks/{webhook}/ping', [WebhookController::class, 'ping'])->whereNumber('webhook');
});
