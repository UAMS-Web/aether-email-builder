<?php

declare(strict_types=1);

use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Route;
use UAMSWeb\Aether\EmailBuilder\Http\Controllers\SignupController;
use UAMSWeb\Aether\EmailBuilder\Http\Controllers\SubscriberController;

/*
| The public signup routes, under Statamic's action prefix and the add-on's handle
| (`/!/aether-email-builder/...`), in the `web` middleware group. Every page but the
| form's own submission is reached by a signed link.
*/

Route::post('signup', [SignupController::class, 'submit'])->name('aether-email-builder.signup.submit');
Route::get('signup/confirm', [SignupController::class, 'show'])->name('aether-email-builder.signup.confirm');
Route::post('signup/confirm', [SignupController::class, 'confirm'])->name('aether-email-builder.signup.confirmed');
Route::get('signup/cancel', [SignupController::class, 'cancel'])->name('aether-email-builder.signup.cancel');
Route::get('preferences', [SubscriberController::class, 'preferences'])->name('aether-email-builder.signup.preferences');
Route::post('preferences', [SubscriberController::class, 'update'])->name('aether-email-builder.signup.preferences.update');
Route::get('unsubscribe', [SubscriberController::class, 'unsubscribePage'])->name('aether-email-builder.signup.unsubscribe');

// A mail client's one-click unsubscribe carries no form token, so the signed link alone authorizes it
Route::post('unsubscribe', [SubscriberController::class, 'unsubscribe'])
    ->withoutMiddleware([ValidateCsrfToken::class, VerifyCsrfToken::class])
    ->name('aether-email-builder.signup.unsubscribed');
