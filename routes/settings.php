<?php

use App\Http\Controllers\Settings\AccessTokenController;
use App\Http\Controllers\Settings\ActivityController;
use App\Http\Controllers\Settings\NotificationController;
use App\Http\Controllers\Settings\PasswordController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use App\Http\Controllers\Settings\SshKeyController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::middleware('auth')->group(function () {
    Route::redirect('settings', 'settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::get('settings/profile/export', [ProfileController::class, 'export'])->middleware('password.confirm')->name('profile.export');

    Route::get('settings/password', [PasswordController::class, 'edit'])->name('password.edit');
    Route::put('settings/password', [PasswordController::class, 'update'])->name('password.update');

    Route::middleware('password.confirm')->name('security.')->group(function () {
        Route::get('settings/security', [SecurityController::class, 'show'])->name('show');
        Route::post('settings/two-factor', [SecurityController::class, 'startTwoFactor'])->name('two-factor.start');
        Route::post('settings/two-factor/confirm', [SecurityController::class, 'confirmTwoFactor'])->middleware('throttle:10,1,two-factor')->name('two-factor.confirm');
        Route::post('settings/two-factor/recovery-codes', [SecurityController::class, 'renewRecoveryCodes'])->name('two-factor.recovery-codes');
        Route::delete('settings/two-factor', [SecurityController::class, 'disableTwoFactor'])->name('two-factor.disable');
        Route::delete('settings/sign-on/{identity}', [SecurityController::class, 'untie'])->whereNumber('identity')->name('sign-on.untie');
        Route::delete('settings/sessions', [SecurityController::class, 'endOtherSessions'])->name('sessions.end');
    });

    Route::get('settings/notifications', [NotificationController::class, 'edit'])->name('notifications.edit');
    Route::put('settings/notifications', [NotificationController::class, 'update'])->name('notifications.update');

    Route::get('settings/activity', ActivityController::class)->name('activity');

    // Before the form and not after it: whoever has filled it in must not do it twice
    Route::get('settings/tokens', [AccessTokenController::class, 'index'])->middleware('password.confirm')->name('tokens.index');
    Route::post('settings/tokens', [AccessTokenController::class, 'store'])->middleware('password.confirm')->name('tokens.store');
    Route::delete('settings/tokens/{token}', [AccessTokenController::class, 'destroy'])->name('tokens.destroy');

    Route::get('settings/ssh-keys', [SshKeyController::class, 'index'])->middleware('password.confirm')->name('ssh-keys.index');
    Route::post('settings/ssh-keys', [SshKeyController::class, 'store'])->middleware('password.confirm')->name('ssh-keys.store');
    Route::delete('settings/ssh-keys/{key}', [SshKeyController::class, 'destroy'])->whereNumber('key')->name('ssh-keys.destroy');

    Route::get('settings/appearance', function () {
        return Inertia::render('settings/appearance');
    })->name('appearance');
});
