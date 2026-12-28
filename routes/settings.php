<?php

use App\Http\Controllers\Settings\AccessTokenController;
use App\Http\Controllers\Settings\PasswordController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SshKeyController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::middleware('auth')->group(function () {
    Route::redirect('settings', 'settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::get('settings/password', [PasswordController::class, 'edit'])->name('password.edit');
    Route::put('settings/password', [PasswordController::class, 'update'])->name('password.update');

    Route::get('settings/tokens', [AccessTokenController::class, 'index'])->name('tokens.index');
    Route::post('settings/tokens', [AccessTokenController::class, 'store'])->name('tokens.store');
    Route::delete('settings/tokens/{token}', [AccessTokenController::class, 'destroy'])->name('tokens.destroy');

    Route::get('settings/ssh-keys', [SshKeyController::class, 'index'])->name('ssh-keys.index');
    Route::post('settings/ssh-keys', [SshKeyController::class, 'store'])->name('ssh-keys.store');
    Route::delete('settings/ssh-keys/{key}', [SshKeyController::class, 'destroy'])->whereNumber('key')->name('ssh-keys.destroy');

    Route::get('settings/appearance', function () {
        return Inertia::render('settings/appearance');
    })->name('appearance');
});
