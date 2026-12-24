<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use UAMSWeb\Aether\EmailBuilder\Http\Controllers\CampaignPreviewController;

// A campaign's live preview targets, under the action route prefix and the add-on's slug
Route::get('preview/{part}', CampaignPreviewController::class)
    ->whereIn('part', CampaignPreviewController::PARTS)
    ->name('aether-email-builder.preview');
