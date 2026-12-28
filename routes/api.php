<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\AuditController;
use App\Http\Controllers\Api\BranchRuleController;
use App\Http\Controllers\Api\CipiServerController;
use App\Http\Controllers\Api\ContentController;
use App\Http\Controllers\Api\DeploymentController;
use App\Http\Controllers\Api\DeployTokenController;
use App\Http\Controllers\Api\MemberController;
use App\Http\Controllers\Api\MirrorController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\PackageController;
use App\Http\Controllers\Api\PeopleController;
use App\Http\Controllers\Api\PipelineController;
use App\Http\Controllers\Api\ProjectController;
use App\Http\Controllers\Api\PullRequestController;
use App\Http\Controllers\Api\RepositoryController;
use App\Http\Controllers\Api\SecretController;
use App\Http\Controllers\Api\SecurityController;
use App\Http\Controllers\Api\ServerController;
use App\Http\Controllers\Api\WebhookController;
use App\Http\Middleware\RequireAdmin;
use App\Http\Middleware\RequireFullToken;
use Illuminate\Support\Facades\Route;

/*
 * The API, under /api/v1: see docs/api.md. bootstrap/app.php asks every
 * request for a token before anything else here is looked at.
 *
 * What the pages ask the password for again asks here for a token that opens
 * everything: RequireFullToken.
 */

Route::name('api.')->group(function () {
    Route::get('user', AccountController::class)->name('user');
    Route::get('user/notifications', [NotificationController::class, 'show'])->name('notifications.show');
    Route::put('user/notifications', [NotificationController::class, 'update'])->name('notifications.update');

    // Projects, and who is in them
    Route::get('projects', [ProjectController::class, 'index'])->name('projects.index');
    Route::post('projects', [ProjectController::class, 'store'])->name('projects.store');
    Route::prefix('projects/{project}')->group(function () {
        Route::get('/', [ProjectController::class, 'show'])->name('projects.show');
        Route::get('repositories', [RepositoryController::class, 'ofProject'])->name('projects.repositories');
        Route::post('repositories', [RepositoryController::class, 'store'])->name('repositories.store');
        Route::get('members', [MemberController::class, 'index'])->name('members.index');
        Route::get('audit', AuditController::class)->name('audit');

        Route::get('secrets', [SecretController::class, 'index'])->name('secrets.index');
        Route::put('secrets/{name}', [SecretController::class, 'update'])->name('secrets.update');
        Route::delete('secrets/{name}', [SecretController::class, 'destroy'])->name('secrets.destroy');

        Route::middleware(RequireFullToken::class)->withoutScopedBindings()->group(function () {
            Route::put('/', [ProjectController::class, 'update'])->name('projects.update');
            Route::delete('/', [ProjectController::class, 'destroy'])->name('projects.destroy');
            Route::post('members', [MemberController::class, 'store'])->name('members.store');
            Route::put('members/{user}', [MemberController::class, 'update'])->whereNumber('user')->name('members.update');
            Route::delete('members/{user}', [MemberController::class, 'destroy'])->whereNumber('user')->name('members.destroy');
            Route::get('invitations', [MemberController::class, 'invitations'])->name('members.invitations');
            Route::post('invitations/{invitation}', [MemberController::class, 'renewInvitation'])->whereNumber('invitation')->name('members.invitations.renew');
            Route::delete('invitations/{invitation}', [MemberController::class, 'withdrawInvitation'])->whereNumber('invitation')->name('members.invitations.withdraw');
        });
    });

    Route::get('repositories', [RepositoryController::class, 'index'])->name('repositories.index');

    Route::scopeBindings()->prefix('repositories/{project}/{repository}')->group(function () {
        Route::get('/', [RepositoryController::class, 'show'])->name('repositories.show');
        Route::get('branches', [RepositoryController::class, 'branches'])->name('repositories.branches');
        Route::get('tags', [RepositoryController::class, 'tags'])->name('repositories.tags');
        Route::get('branch-rules', [BranchRuleController::class, 'index'])->name('branch-rules.index');

        Route::middleware(RequireFullToken::class)->group(function () {
            Route::put('/', [RepositoryController::class, 'update'])->name('repositories.update');
            Route::delete('/', [RepositoryController::class, 'destroy'])->name('repositories.destroy');
            Route::post('move', [RepositoryController::class, 'move'])->name('repositories.move');
            Route::post('branch-rules', [BranchRuleController::class, 'store'])->name('branch-rules.store');
            Route::put('branch-rules/{rule}', [BranchRuleController::class, 'update'])->whereNumber('rule')->name('branch-rules.update');
            Route::delete('branch-rules/{rule}', [BranchRuleController::class, 'destroy'])->whereNumber('rule')->name('branch-rules.destroy');
        });

        // The code
        Route::get('commits', [RepositoryController::class, 'commits'])->name('repositories.commits');
        Route::get('commits/{sha}', [ContentController::class, 'changes'])->where('sha', '[0-9a-f]{7,64}')->name('repositories.commit');
        Route::get('compare', [ContentController::class, 'compare'])->name('repositories.compare');
        Route::get('contents/{path?}', [ContentController::class, 'show'])->where('path', '.*')->name('contents.show');
        Route::put('contents/{path}', [ContentController::class, 'update'])->where('path', '.*')->name('contents.update');
        Route::get('archive', [ContentController::class, 'archive'])->name('repositories.archive');

        Route::get('pulls', [PullRequestController::class, 'index'])->name('pulls.index');
        Route::post('pulls', [PullRequestController::class, 'store'])->name('pulls.store');
        Route::prefix('pulls/{number}')->whereNumber(['number', 'comment'])->name('pulls.')->group(function () {
            Route::get('/', [PullRequestController::class, 'show'])->name('show');
            Route::put('/', [PullRequestController::class, 'update'])->name('update');
            Route::put('state', [PullRequestController::class, 'state'])->name('state');
            Route::put('reviewers', [PullRequestController::class, 'reviewers'])->name('reviewers');
            Route::post('reviews', [PullRequestController::class, 'review'])->name('review');
            Route::get('timeline', [PullRequestController::class, 'timeline'])->name('timeline');
            Route::get('comments', [PullRequestController::class, 'comments'])->name('comments.index');
            Route::post('comments', [PullRequestController::class, 'comment'])->name('comments.store');
            Route::put('comments/{comment}', [PullRequestController::class, 'editComment'])->name('comments.update');
            Route::delete('comments/{comment}', [PullRequestController::class, 'deleteComment'])->name('comments.destroy');
            Route::put('comments/{comment}/resolved', [PullRequestController::class, 'resolve'])->name('comments.resolve');
            Route::get('commits', [PullRequestController::class, 'commits'])->name('commits');
            Route::get('changes', [PullRequestController::class, 'changes'])->name('changes');
            Route::post('merge', [PullRequestController::class, 'merge'])->name('merge');
            Route::delete('branch', [PullRequestController::class, 'deleteBranch'])->name('branch');
        });

        Route::get('pipelines', [PipelineController::class, 'index'])->name('pipelines.index');
        Route::post('pipelines', [PipelineController::class, 'store'])->name('pipelines.store');
        Route::get('pipelines/{number}', [PipelineController::class, 'show'])->whereNumber('number')->name('pipelines.show');
        Route::get('pipelines/{number}/steps/{step}/log', [PipelineController::class, 'log'])->whereNumber(['number', 'step'])->name('pipelines.log');
        Route::get('pipelines/{number}/artifacts/{artifact}', [PipelineController::class, 'artifact'])->whereNumber(['number', 'artifact'])->name('pipelines.artifact');
        Route::post('pipelines/{number}/cancel', [PipelineController::class, 'cancel'])->whereNumber('number')->name('pipelines.cancel');
        Route::post('pipelines/{number}/rerun', [PipelineController::class, 'rerun'])->whereNumber('number')->name('pipelines.rerun');

        // Where the code runs
        Route::get('deployments', [DeploymentController::class, 'index'])->name('deployments.index');
        Route::post('deployments', [DeploymentController::class, 'store'])->name('deployments.store');
        Route::prefix('deployments/{number}')->whereNumber('number')->name('deployments.')->group(function () {
            Route::get('/', [DeploymentController::class, 'show'])->name('show');
            Route::post('approve', [DeploymentController::class, 'approve'])->name('approve');
            Route::post('reject', [DeploymentController::class, 'reject'])->name('reject');
            Route::post('cancel', [DeploymentController::class, 'cancel'])->name('cancel');
        });
        Route::get('environments', [DeploymentController::class, 'environments'])->name('environments.index');
        Route::put('environments/{environment}', [DeploymentController::class, 'update'])->name('environments.update');
        Route::post('environments/{environment}/check', [DeploymentController::class, 'check'])->middleware('throttle:20,1')->name('environments.check');
        Route::post('environments/{environment}/rollback', [DeploymentController::class, 'rollback'])->name('environments.rollback');
        Route::post('environments/{environment}/application', [DeploymentController::class, 'createApp'])->name('environments.application');

        Route::get('security', [SecurityController::class, 'show'])->name('security.show');
        Route::put('security', [SecurityController::class, 'update'])->name('security.update');
        Route::post('security/scan', [SecurityController::class, 'scan'])->middleware('throttle:20,1')->name('security.scan');
        Route::get('security/findings', [SecurityController::class, 'findings'])->name('security.findings');
        Route::put('security/findings/{fingerprint}', [SecurityController::class, 'dismiss'])->name('security.dismiss');
        Route::delete('security/findings/{fingerprint}', [SecurityController::class, 'reopen'])->name('security.reopen');

        // Who is told, and who takes a copy
        Route::get('deploy-tokens', [DeployTokenController::class, 'index'])->name('deploy-tokens.index');
        Route::post('deploy-tokens', [DeployTokenController::class, 'store'])->name('deploy-tokens.store');
        Route::delete('deploy-tokens/{token}', [DeployTokenController::class, 'destroy'])->whereNumber('token')->name('deploy-tokens.destroy');

        Route::get('webhooks', [WebhookController::class, 'index'])->name('webhooks.index');
        Route::post('webhooks', [WebhookController::class, 'store'])->name('webhooks.store');
        Route::delete('webhooks/{webhook}', [WebhookController::class, 'destroy'])->whereNumber('webhook')->name('webhooks.destroy');
        Route::post('webhooks/{webhook}/ping', [WebhookController::class, 'ping'])->whereNumber('webhook')->name('webhooks.ping');

        Route::get('mirror', [MirrorController::class, 'show'])->name('mirror.show');
        Route::put('mirror', [MirrorController::class, 'update'])->middleware('throttle:20,1')->name('mirror.update');
        Route::delete('mirror', [MirrorController::class, 'destroy'])->name('mirror.destroy');
        Route::post('mirror/sync', [MirrorController::class, 'sync'])->middleware('throttle:20,1')->name('mirror.sync');
    });

    // In all the projects of the person
    Route::get('environments', [DeploymentController::class, 'everywhere'])->name('environments.everywhere');
    Route::get('security/findings', [SecurityController::class, 'everywhere'])->name('security.everywhere');

    // The registry
    Route::get('packages', [PackageController::class, 'index'])->name('packages.index');
    Route::post('packages', [PackageController::class, 'store'])->name('packages.store');
    Route::get('packages/{ecosystem}/{name}', [PackageController::class, 'show'])->where(['ecosystem' => 'composer|npm', 'name' => '.+'])->name('packages.show');
    Route::prefix('packages/{package}')->whereNumber('package')->name('packages.')->group(function () {
        Route::put('/', [PackageController::class, 'update'])->name('update');
        Route::delete('/', [PackageController::class, 'destroy'])->name('destroy');
        Route::post('sync', [PackageController::class, 'sync'])->name('sync');
        Route::post('projects', [PackageController::class, 'share'])->name('share');
        Route::delete('projects/{shared}', [PackageController::class, 'unshare'])->name('unshare');
        Route::post('versions', [PackageController::class, 'decide'])->name('decide');
    });
    Route::get('package-rules', [PackageController::class, 'rules'])->name('packages.rules');
    Route::put('package-rules', [PackageController::class, 'setRules'])->middleware([RequireFullToken::class, RequireAdmin::class])->name('packages.rules.update');

    // The whole server, for administrators
    Route::middleware([RequireFullToken::class, RequireAdmin::class])->prefix('server')->name('server.')->group(function () {
        Route::get('/', [ServerController::class, 'show'])->name('show');
        Route::get('projects', [ServerController::class, 'projects'])->name('projects');
        Route::put('updates', [ServerController::class, 'setUpdates'])->name('updates.set');
        Route::post('updates', [ServerController::class, 'update'])->name('updates.start');
        Route::post('updates/check', [ServerController::class, 'checkUpdates'])->name('updates.check');
        Route::get('backups', [ServerController::class, 'backups'])->name('backups.index');
        Route::post('backups', [ServerController::class, 'backUp'])->name('backups.start');

        Route::get('people', [PeopleController::class, 'index'])->name('people.index');
        Route::get('people/settings', [PeopleController::class, 'settings'])->name('people.settings');
        Route::put('people/settings', [PeopleController::class, 'saveSettings'])->name('people.settings.update');
        Route::prefix('people/{user}')->whereNumber('user')->name('people.')->withoutScopedBindings()->group(function () {
            Route::get('/', [PeopleController::class, 'show'])->name('show');
            Route::put('/', [PeopleController::class, 'update'])->name('update');
            Route::delete('/', [PeopleController::class, 'destroy'])->name('destroy');
            Route::delete('doors', [PeopleController::class, 'closeDoors'])->name('doors');
            Route::get('export', [PeopleController::class, 'export'])->name('export');
            Route::put('projects/{project}', [PeopleController::class, 'join'])->name('join');
            Route::delete('projects/{project}', [PeopleController::class, 'leave'])->name('leave');
        });
        Route::get('invitations', [PeopleController::class, 'invitations'])->name('invitations.index');
        Route::post('invitations', [PeopleController::class, 'invite'])->name('invitations.store');
        Route::post('invitations/{invitation}', [PeopleController::class, 'renewInvitation'])->whereNumber('invitation')->name('invitations.renew');
        Route::delete('invitations/{invitation}', [PeopleController::class, 'withdrawInvitation'])->whereNumber('invitation')->name('invitations.withdraw');

        Route::get('cipi', [CipiServerController::class, 'index'])->name('cipi.index');
        Route::post('cipi', [CipiServerController::class, 'store'])->name('cipi.store');
        Route::get('cipi/{server}', [CipiServerController::class, 'show'])->whereNumber('server')->name('cipi.show');
        Route::put('cipi/{server}', [CipiServerController::class, 'update'])->whereNumber('server')->name('cipi.update');
        Route::delete('cipi/{server}', [CipiServerController::class, 'destroy'])->whereNumber('server')->name('cipi.destroy');
        Route::post('cipi/{server}/check', [CipiServerController::class, 'check'])->whereNumber('server')->middleware('throttle:20,1')->name('cipi.check');
    });
});
