<?php

declare(strict_types=1);

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use UAMSWeb\Aether\EmailBuilder\Http\Controllers\CampaignLivePreviewController;
use UAMSWeb\Aether\EmailBuilder\Http\Controllers\SignupController;
use UAMSWeb\Aether\EmailBuilder\Http\Controllers\SubscriberController;

/*
| The public signup routes, under Statamic's action prefix and the add-on's handle
| (`/!/aether-email-builder/...`), in the `web` middleware group. Statamic names them under
| its own `statamic.` prefix, so `route()` calls them `statamic.aether-email-builder.signup.*`.
|
| Every route but the form's own submission is reached by a signed link, and runs with no
| session: a session would store the link, address and all, as the previous URL. The signed
| token is what authorizes each of them, so they need no form token either, which is also
| what a mail client's one-click unsubscribe (RFC 8058) sends.
|
| A campaign's live preview targets run with no session too: their address carries the
| live preview token, which a session would store as the previous URL.
*/

Route::post('signup', [SignupController::class, 'submit'])->name('aether-email-builder.signup.submit');

Route::withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class, ValidateCsrfToken::class, VerifyCsrfToken::class])->group(function (): void {
    Route::get('signup/confirm', [SignupController::class, 'show'])->name('aether-email-builder.signup.confirm');
    Route::post('signup/confirm', [SignupController::class, 'confirm'])->name('aether-email-builder.signup.confirmed');
    Route::get('signup/cancel', [SignupController::class, 'cancel'])->name('aether-email-builder.signup.cancel');
    Route::get('preferences', [SubscriberController::class, 'preferences'])->name('aether-email-builder.signup.preferences');
    Route::post('preferences', [SubscriberController::class, 'update'])->name('aether-email-builder.signup.preferences.update');
    Route::get('unsubscribe', [SubscriberController::class, 'unsubscribePage'])->name('aether-email-builder.signup.unsubscribe');
    Route::post('unsubscribe', [SubscriberController::class, 'unsubscribe'])->name('aether-email-builder.signup.unsubscribed');
    Route::get('preview/{part}', CampaignLivePreviewController::class)
        ->whereIn('part', CampaignLivePreviewController::PARTS)
        ->name('aether-email-builder.live-preview');
});
