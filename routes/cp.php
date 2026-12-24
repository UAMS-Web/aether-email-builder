<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use UAMSWeb\Aether\EmailBuilder\Http\Controllers\CampaignPreviewController;

// A campaign's preview page in the Control Panel, the compiled email it frames, and its parts as files
Route::get('aether-email-builder/campaigns/{id}/preview', [CampaignPreviewController::class, 'show'])
    ->name('aether-email-builder.preview');
Route::get('aether-email-builder/campaigns/{id}/preview/email', [CampaignPreviewController::class, 'email'])
    ->name('aether-email-builder.preview.email');
Route::get('aether-email-builder/campaigns/{id}/preview/download/{format}', [CampaignPreviewController::class, 'download'])
    ->whereIn('format', array_keys(CampaignPreviewController::DOWNLOADS))
    ->name('aether-email-builder.preview.download');
