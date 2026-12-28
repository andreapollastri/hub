<?php

use App\Http\Controllers\AuditController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\CommitController;
use App\Http\Controllers\DeploymentController;
use App\Http\Controllers\IntegrationController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\MemberController;
use App\Http\Controllers\PackageController;
use App\Http\Controllers\PackageRulesController;
use App\Http\Controllers\PeopleController;
use App\Http\Controllers\PipelineController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\ProjectSettingsController;
use App\Http\Controllers\PullRequestController;
use App\Http\Controllers\RepositoryController;
use App\Http\Controllers\RepositoryFileController;
use App\Http\Controllers\RepositorySettingsController;
use App\Http\Controllers\SecretController;
use App\Http\Controllers\SecurityController;
use App\Http\Controllers\ServerController;
use App\Http\Controllers\SingleSignOnController;
use App\Http\Controllers\UpdateController;
use App\Http\Middleware\RequireAdmin;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => to_route('projects.index'))->name('home');

// For whoever has an account and for whoever is about to have one.
Route::middleware('throttle:30,1,invitations')->group(function () {
    Route::get('invitation/{token}', [InvitationController::class, 'show'])->name('invitations.show');
    Route::post('invitation/{token}', [InvitationController::class, 'accept'])->name('invitations.accept');
});

Route::middleware(['auth'])->group(function () {
    Route::get('dashboard', fn () => to_route('projects.index'))->name('dashboard');

    Route::get('projects', [ProjectController::class, 'index'])->name('projects.index');
    Route::post('projects', [ProjectController::class, 'store'])->name('projects.store');
    Route::get('projects/{project}', [ProjectController::class, 'show'])->name('projects.show');
    Route::post('projects/{project}/repositories', [RepositoryController::class, 'store'])->name('repositories.store');

    // No repository is called "-", so what is under it never hides one.
    Route::get('projects/{project}/-/audit', [AuditController::class, 'index'])->name('audit.index');
    Route::get('projects/{project}/-/audit.csv', [AuditController::class, 'export'])->name('audit.export');

    // Who gets in, and what the project is: for its owners.
    Route::delete('projects/{project}/-/membership', [MemberController::class, 'leave'])->name('members.leave');
    Route::middleware('password.confirm')->group(function () {
        Route::get('projects/{project}/-/members', [MemberController::class, 'index'])->name('members.index');
        Route::post('projects/{project}/-/members', [MemberController::class, 'store'])->name('members.store');
        Route::put('projects/{project}/-/members/{user}', [MemberController::class, 'update'])->withoutScopedBindings()->name('members.update');
        Route::delete('projects/{project}/-/members/{user}', [MemberController::class, 'destroy'])->withoutScopedBindings()->name('members.destroy');
        Route::post('projects/{project}/-/invitations/{invitation}', [MemberController::class, 'renewInvitation'])->whereNumber('invitation')->name('members.invitations.renew');
        Route::delete('projects/{project}/-/invitations/{invitation}', [MemberController::class, 'withdrawInvitation'])->whereNumber('invitation')->name('members.invitations.withdraw');

        Route::get('projects/{project}/-/settings', [ProjectSettingsController::class, 'edit'])->name('projects.settings');
        Route::put('projects/{project}/-/settings', [ProjectSettingsController::class, 'update'])->name('projects.update');
        Route::delete('projects/{project}/-/settings', [ProjectSettingsController::class, 'destroy'])->name('projects.destroy');
    });

    // "secrets" is a reserved repository name, so these never hide a repository.
    Route::get('projects/{project}/secrets', [SecretController::class, 'index'])->name('secrets.index');
    Route::post('projects/{project}/secrets', [SecretController::class, 'store'])->name('secrets.store');
    Route::delete('projects/{project}/secrets/{secret}', [SecretController::class, 'destroy'])->whereNumber('secret')->name('secrets.destroy');

    // The server itself, for administrators.
    Route::middleware(RequireAdmin::class)->group(function () {
        Route::get('updates/status', [UpdateController::class, 'status'])->name('updates.status');
        Route::get('backups/status', [BackupController::class, 'status'])->name('backups.status');

        Route::middleware('password.confirm')->group(function () {
            Route::get('updates', [UpdateController::class, 'index'])->name('updates.index');
            Route::post('updates', [UpdateController::class, 'start'])->name('updates.start');
            Route::post('updates/check', [UpdateController::class, 'check'])->name('updates.check');
            Route::put('updates/channel', [UpdateController::class, 'channel'])->name('updates.channel');
            Route::put('updates/automatic', [UpdateController::class, 'automatic'])->name('updates.automatic');

            Route::get('people', [PeopleController::class, 'index'])->name('people.index');
            Route::put('people/settings', [PeopleController::class, 'settings'])->name('people.settings');
            Route::post('people/invitations', [PeopleController::class, 'invite'])->name('people.invite');
            Route::post('people/invitations/{invitation}', [PeopleController::class, 'renewInvitation'])->whereNumber('invitation')->name('people.invitations.renew');
            Route::delete('people/invitations/{invitation}', [PeopleController::class, 'withdrawInvitation'])->whereNumber('invitation')->name('people.invitations.withdraw');
            Route::prefix('people/{user}')->whereNumber('user')->name('people.')->group(function () {
                Route::get('/', [PeopleController::class, 'show'])->name('show');
                Route::put('/', [PeopleController::class, 'update'])->name('update');
                Route::delete('/', [PeopleController::class, 'destroy'])->name('destroy');
                Route::put('admin', [PeopleController::class, 'admin'])->name('admin');
                Route::put('suspended', [PeopleController::class, 'suspended'])->name('suspended');
                Route::post('password-link', [PeopleController::class, 'passwordLink'])->name('password-link');
                Route::delete('doors', [PeopleController::class, 'closeDoors'])->name('doors');
                Route::delete('two-factor', [PeopleController::class, 'turnOffTwoFactor'])->name('two-factor');
                Route::delete('sign-on/{identity}', [PeopleController::class, 'untie'])->whereNumber('identity')->withoutScopedBindings()->name('untie');
                Route::get('export', [PeopleController::class, 'export'])->name('export');
                Route::put('projects/{project}', [PeopleController::class, 'membership'])->withoutScopedBindings()->name('membership');
            });

            Route::prefix('single-sign-on')->name('single-sign-on.')->group(function () {
                Route::get('/', [SingleSignOnController::class, 'index'])->name('index');
                Route::post('/', [SingleSignOnController::class, 'store'])->name('store');
                Route::put('only', [SingleSignOnController::class, 'only'])->name('only');
                Route::post('{slug}/test', [SingleSignOnController::class, 'test'])->middleware('throttle:20,1')->name('test');
                Route::put('{provider}', [SingleSignOnController::class, 'update'])->whereNumber('provider')->name('update');
                Route::delete('{provider}', [SingleSignOnController::class, 'destroy'])->whereNumber('provider')->name('destroy');
            });

            Route::get('servers', [ServerController::class, 'index'])->name('servers.index');
            Route::post('servers', [ServerController::class, 'store'])->name('servers.store');
            Route::put('servers/{server}', [ServerController::class, 'update'])->whereNumber('server')->name('servers.update');
            Route::delete('servers/{server}', [ServerController::class, 'destroy'])->whereNumber('server')->name('servers.destroy');
            Route::post('servers/{server}/check', [ServerController::class, 'check'])->whereNumber('server')->middleware('throttle:20,1')->name('servers.check');

            Route::get('backups', [BackupController::class, 'index'])->name('backups.index');
            Route::post('backups', [BackupController::class, 'start'])->name('backups.start');
            Route::put('backups/settings', [BackupController::class, 'settings'])->name('backups.settings');
            Route::get('backups/recovery-sheet', [BackupController::class, 'sheet'])->name('backups.sheet');
            Route::post('backups/destinations', [BackupController::class, 'store'])->name('backups.store');
            Route::get('backups/destinations/{destination}', [BackupController::class, 'show'])->name('backups.show');
            Route::put('backups/destinations/{destination}', [BackupController::class, 'update'])->name('backups.update');
            Route::delete('backups/destinations/{destination}', [BackupController::class, 'destroy'])->name('backups.destroy');
            Route::put('backups/destinations/{destination}/enabled', [BackupController::class, 'pause'])->name('backups.pause');
            Route::post('backups/destinations/{destination}/test', [BackupController::class, 'test'])->name('backups.test');
            Route::post('backups/destinations/{destination}/restore', [BackupController::class, 'restore'])->name('backups.restore');
        });
    });

    // Where the code runs, in all the projects of a person
    Route::get('deployments', [DeploymentController::class, 'overview'])->name('deployments.overview');

    // What is wrong in the code, in all the projects of a person
    Route::get('security', [SecurityController::class, 'index'])->name('security.index');

    // The registry: private packages, mirrored public ones, and the rules that guard them.
    Route::get('packages', [PackageController::class, 'index'])->name('packages.index');
    Route::post('packages', [PackageController::class, 'store'])->name('packages.store');
    Route::get('packages/rules', [PackageRulesController::class, 'edit'])->name('packages.rules');
    Route::put('packages/rules', [PackageRulesController::class, 'update'])->name('packages.rules.update');
    Route::get('packages/{ecosystem}/{name}', [PackageController::class, 'show'])->where(['ecosystem' => 'composer|npm', 'name' => '.+'])->name('packages.show');
    Route::whereNumber('package')->group(function () {
        Route::delete('packages/{package}', [PackageController::class, 'destroy'])->name('packages.destroy');
        Route::post('packages/{package}/sync', [PackageController::class, 'sync'])->name('packages.sync');
        Route::post('packages/{package}/status', [PackageController::class, 'status'])->name('packages.status');
        Route::post('packages/{package}/cooldown', [PackageController::class, 'cooldown'])->name('packages.cooldown');
        Route::post('packages/{package}/gate', [PackageController::class, 'gate'])->name('packages.gate');
        Route::post('packages/{package}/projects', [PackageController::class, 'share'])->name('packages.share');
        Route::delete('packages/{package}/projects/{shared}', [PackageController::class, 'unshare'])->whereNumber('shared')->name('packages.unshare');
        Route::post('packages/{package}/versions', [PackageController::class, 'decide'])->name('packages.decide');
    });

    // Paths below carry a revision followed by a file path, for example
    // "tree/feature/login/app/Models". Both parts may contain slashes.
    Route::scopeBindings()->prefix('projects/{project}/{repository}')->group(function () {
        Route::get('/', [RepositoryController::class, 'show'])->name('repositories.show');
        Route::get('tree/{path}', [RepositoryController::class, 'show'])->where('path', '.*')->name('repositories.tree');
        Route::get('blob/{path}', [RepositoryController::class, 'blob'])->where('path', '.*')->name('repositories.blob');
        Route::get('archive/{ref}.zip', [RepositoryController::class, 'archive'])->where('ref', '.*')->name('repositories.archive');
        Route::get('edit/{path}', [RepositoryFileController::class, 'edit'])->where('path', '.*')->name('repositories.edit');
        Route::put('edit/{path}', [RepositoryFileController::class, 'update'])->where('path', '.*')->name('repositories.update');

        Route::middleware('password.confirm')->group(function () {
            Route::get('settings', [RepositorySettingsController::class, 'edit'])->name('repositories.settings');
            Route::put('settings', [RepositorySettingsController::class, 'update'])->name('repositories.settings.update');
            Route::post('settings/move', [RepositorySettingsController::class, 'move'])->name('repositories.move');
            Route::delete('settings', [RepositorySettingsController::class, 'destroy'])->name('repositories.destroy');
            Route::post('settings/branches', [RepositorySettingsController::class, 'protect'])->name('repositories.branches.store');
            Route::put('settings/branches/{rule}', [RepositorySettingsController::class, 'protect'])->whereNumber('rule')->name('repositories.branches.update');
            Route::delete('settings/branches/{rule}', [RepositorySettingsController::class, 'unprotect'])->whereNumber('rule')->name('repositories.branches.destroy');
        });

        Route::get('integrations', [IntegrationController::class, 'index'])->name('integrations.index');
        Route::post('integrations/deploy-tokens', [IntegrationController::class, 'storeDeployToken'])->name('integrations.deploy-tokens.store');
        Route::delete('integrations/deploy-tokens/{token}', [IntegrationController::class, 'destroyDeployToken'])->whereNumber('token')->name('integrations.deploy-tokens.destroy');
        Route::post('integrations/webhooks', [IntegrationController::class, 'storeWebhook'])->name('integrations.webhooks.store');
        Route::delete('integrations/webhooks/{webhook}', [IntegrationController::class, 'destroyWebhook'])->whereNumber('webhook')->name('integrations.webhooks.destroy');
        Route::post('integrations/webhooks/{webhook}/ping', [IntegrationController::class, 'pingWebhook'])->whereNumber('webhook')->name('integrations.webhooks.ping');

        Route::put('integrations/mirror', [IntegrationController::class, 'saveMirror'])->middleware('throttle:20,1')->name('integrations.mirror.save');
        Route::post('integrations/mirror/sync', [IntegrationController::class, 'syncMirror'])->middleware('throttle:20,1')->name('integrations.mirror.sync');
        Route::delete('integrations/mirror', [IntegrationController::class, 'destroyMirror'])->name('integrations.mirror.destroy');

        Route::get('commits/{ref}', [CommitController::class, 'index'])->where('ref', '.*')->name('commits.index');
        Route::get('commit/{sha}', [CommitController::class, 'show'])->where('sha', '[0-9a-f]{7,64}')->name('commits.show');

        Route::get('pulls', [PullRequestController::class, 'index'])->name('pulls.index');
        Route::get('pulls/new', [PullRequestController::class, 'create'])->name('pulls.create');
        Route::post('pulls', [PullRequestController::class, 'store'])->name('pulls.store');
        Route::prefix('pulls/{number}')->whereNumber(['number', 'comment'])->name('pulls.')->group(function () {
            Route::get('/{tab?}', [PullRequestController::class, 'show'])->whereIn('tab', ['commits', 'changes'])->name('show');
            Route::put('/', [PullRequestController::class, 'update'])->name('update');
            Route::put('state', [PullRequestController::class, 'state'])->name('state');
            Route::put('reviewers', [PullRequestController::class, 'reviewers'])->name('reviewers');
            Route::post('reviews', [PullRequestController::class, 'review'])->name('review');
            Route::post('comments', [PullRequestController::class, 'comment'])->name('comment');
            Route::put('comments/{comment}', [PullRequestController::class, 'editComment'])->name('comments.update');
            Route::delete('comments/{comment}', [PullRequestController::class, 'deleteComment'])->name('comments.destroy');
            Route::put('comments/{comment}/resolved', [PullRequestController::class, 'resolve'])->name('comments.resolve');
            Route::post('merge', [PullRequestController::class, 'merge'])->name('merge');
            Route::delete('branch', [PullRequestController::class, 'deleteBranch'])->name('branch');
        });

        Route::get('security', [SecurityController::class, 'show'])->name('repositories.security');
        Route::put('security', [SecurityController::class, 'update'])->name('repositories.security.update');
        Route::post('security/scan', [SecurityController::class, 'scan'])->middleware('throttle:20,1')->name('repositories.security.scan');
        Route::put('security/findings/{fingerprint}', [SecurityController::class, 'dismiss'])->name('repositories.security.dismiss');
        Route::delete('security/findings/{fingerprint}', [SecurityController::class, 'reopen'])->name('repositories.security.reopen');

        Route::prefix('deployments')->name('deployments.')->group(function () {
            Route::get('/', [DeploymentController::class, 'index'])->name('index');
            Route::post('/', [DeploymentController::class, 'store'])->name('store');
            Route::get('{number}', [DeploymentController::class, 'show'])->whereNumber('number')->name('show');
            Route::post('{number}/approve', [DeploymentController::class, 'approve'])->whereNumber('number')->name('approve');
            Route::post('{number}/reject', [DeploymentController::class, 'reject'])->whereNumber('number')->name('reject');
            Route::post('{number}/cancel', [DeploymentController::class, 'cancel'])->whereNumber('number')->name('cancel');
            Route::put('environments/{environment}', [DeploymentController::class, 'update'])->name('environment');
            Route::post('environments/{environment}/check', [DeploymentController::class, 'check'])->middleware('throttle:20,1')->name('check');
            Route::post('environments/{environment}/rollback', [DeploymentController::class, 'rollback'])->name('rollback');
            Route::post('environments/{environment}/application', [DeploymentController::class, 'createApp'])->name('application');
        });

        Route::get('pipelines', [PipelineController::class, 'index'])->name('pipelines.index');
        Route::post('pipelines', [PipelineController::class, 'store'])->name('pipelines.store');
        Route::get('pipelines/{number}', [PipelineController::class, 'show'])->whereNumber('number')->name('pipelines.show');
        Route::get('pipelines/{number}/steps/{step}', [PipelineController::class, 'log'])->whereNumber(['number', 'step'])->name('pipelines.log');
        Route::get('pipelines/{number}/artifacts/{artifact}', [PipelineController::class, 'artifact'])->whereNumber(['number', 'artifact'])->name('pipelines.artifact');
        Route::post('pipelines/{number}/cancel', [PipelineController::class, 'cancel'])->whereNumber('number')->name('pipelines.cancel');
        Route::post('pipelines/{number}/rerun', [PipelineController::class, 'rerun'])->whereNumber('number')->name('pipelines.rerun');
    });
});

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';
