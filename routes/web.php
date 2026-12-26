<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Statamic\Http\Middleware\AddViewPaths;
use Statamic\Http\Middleware\Localize;
use UAMSWeb\Aether\EmailBuilder\Archive\ArchivePages;
use UAMSWeb\Aether\EmailBuilder\Http\Controllers\CampaignArchiveController;

/*
| A sent campaign's archive page, at the sending site's address: at the root, and under a
| site's path prefix. The controller answers only at the campaign's own address. The site's
| locale and view paths apply, as on its other pages. Nothing is registered with the archive off.
*/
if (ArchivePages::enabled()) {
    Route::middleware([Localize::class, AddViewPaths::class])->group(function (): void {
        Route::get(ArchivePages::path().'/{campaign}', CampaignArchiveController::class)
            ->where('campaign', '[A-Za-z0-9_-]+')
            ->name('aether-email-builder.archive');
        Route::get('{archiveSite}/'.ArchivePages::path().'/{campaign}', CampaignArchiveController::class)
            ->where(['archiveSite' => '.+', 'campaign' => '[A-Za-z0-9_-]+'])
            ->name('aether-email-builder.archive.site');
    });
}
