<?php

use App\Http\Controllers\Settings\AiController;
use App\Http\Controllers\Settings\BannedIpsController;
use App\Http\Controllers\Settings\ChatGptController;
use App\Http\Controllers\Settings\CloudflareController;
use App\Http\Controllers\Settings\ConnectedAppsController;
use App\Http\Controllers\Settings\FinanceController;
use App\Http\Controllers\Settings\PasswordController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\RegistrationController;
use App\Http\Controllers\Settings\TwoFactorAuthenticationController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::middleware('auth')->group(function () {
    Route::redirect('settings', '/settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->middleware('throttle:6,1,profile-delete')->name('profile.destroy');

    Route::get('settings/password', [PasswordController::class, 'edit'])->name('user-password.edit');

    Route::put('settings/password', [PasswordController::class, 'update'])
        ->middleware('throttle:6,1,password')
        ->name('user-password.update');

    Route::get('settings/appearance', function () {
        return Inertia::render('Settings/Appearance');
    })->name('appearance.edit');

    Route::get('settings/two-factor', [TwoFactorAuthenticationController::class, 'show'])
        ->name('two-factor.show');

    // Instance-wide settings belong to the owner (the first user), not to everyone who may register later.
    Route::middleware('can:manage-instance')->group(function () {
        Route::get('settings/registration', [RegistrationController::class, 'edit'])->name('settings.registration.edit');
        Route::patch('settings/registration', [RegistrationController::class, 'update'])->name('settings.registration.update');

        Route::get('settings/ai', [AiController::class, 'edit'])->name('settings.ai.edit');
        Route::patch('settings/ai', [AiController::class, 'update'])->name('settings.ai.update');
        Route::post('settings/ai/models', [AiController::class, 'models'])->middleware('throttle:30,1,ai-models')->name('settings.ai.models');
        Route::post('settings/ai/test', [AiController::class, 'test'])->middleware('throttle:6,1,ai-test')->name('settings.ai.test');
        Route::post('settings/ai/chatgpt', [ChatGptController::class, 'store'])->middleware('throttle:10,1,chatgpt')->name('settings.ai.chatgpt.store');
        Route::patch('settings/ai/chatgpt', [ChatGptController::class, 'update'])->middleware('throttle:10,1,chatgpt')->name('settings.ai.chatgpt.update');
        Route::delete('settings/ai/chatgpt', [ChatGptController::class, 'destroy'])->name('settings.ai.chatgpt.destroy');

        Route::get('settings/banned-ips', [BannedIpsController::class, 'index'])->name('settings.banned-ips.index');
        Route::patch('settings/banned-ips/cloudflare', CloudflareController::class)->name('settings.banned-ips.cloudflare');
        Route::delete('settings/banned-ips/unban', [BannedIpsController::class, 'destroy'])->name('settings.banned-ips.destroy');
    });

    Route::get('settings/connected-apps', [ConnectedAppsController::class, 'index'])->name('settings.connected-apps.index');
    Route::delete('settings/connected-apps/{client}', [ConnectedAppsController::class, 'destroy'])->name('settings.connected-apps.destroy');

    Route::get('settings/finance', [FinanceController::class, 'edit'])
        ->name('settings.finance.edit');
    Route::patch('settings/finance', [FinanceController::class, 'update'])
        ->name('settings.finance.update');
});
