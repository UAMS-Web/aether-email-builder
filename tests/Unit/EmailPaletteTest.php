<?php

declare(strict_types=1);

use UAMSWeb\Aether\EmailBuilder\Compiler\EmailPalette;

/**
 * An email palette keeps every text pair readable in both light and dark mode.
 *
 * @command  vendor/bin/pest tests/Unit/EmailPaletteTest.php
 */
it('measures contrast as WCAG 2.1 defines it', function (string $first, string $second, float $ratio): void {
    expect(round(EmailPalette::contrast($first, $second), 2))->toBe($ratio);
})->with([
    'black on white' => ['#000000', '#ffffff', 21.0],
    'the same color' => ['#777777', '#777777', 1.0],
    'gray on white, in either order' => ['#ffffff', '#767676', 4.54],
]);

it('keeps every pair of the default palette at 4.5:1 or more in both modes', function (string $mode): void {
    $palette = EmailPalette::fromConfig(null);
    $colors = $mode === 'light' ? $palette->light : $palette->dark;

    foreach (['text' => 'surface', 'heading' => 'surface', 'link' => 'surface', 'button_text' => 'button'] as $foreground => $background) {
        expect(EmailPalette::contrast($colors[$foreground], $colors[$background]))->toBeGreaterThanOrEqual(4.5);
    }
})->with(['light', 'dark']);

it('lays a site override over the default palette', function (): void {
    $palette = EmailPalette::fromConfig(['light' => ['link' => '#0000ee'], 'dark' => ['link' => '#aaccff']]);

    expect($palette->light['link'])->toBe('#0000ee')
        ->and($palette->dark['link'])->toBe('#aaccff')
        ->and($palette->light['text'])->toBe(EmailPalette::DEFAULT['light']['text']);
});

it('refuses a pair that loses contrast, naming the mode and the pair', function (string $mode, string $token, string $color, string $pair): void {
    expect(fn (): EmailPalette => EmailPalette::fromConfig([$mode => [$token => $color]]))
        ->toThrow(InvalidArgumentException::class, "The email palette's {$mode} {$pair}:1, below 4.5:1.");
})->with([
    'dark text' => ['dark', 'text', '#333333', "'text' on 'surface' has a contrast of 1.40"],
    'a heading as white as the surface' => ['light', 'heading', '#ffffff', "'heading' on 'surface' has a contrast of 1.00"],
    'a link as white as the surface' => ['light', 'link', '#ffffff', "'link' on 'surface' has a contrast of 1.00"],
    'a button label in the button color' => ['light', 'button_text', '#1d4ed8', "'button_text' on 'button' has a contrast of 1.00"],
]);

it('refuses a malformed palette', function (mixed $config, string $message): void {
    expect(fn (): EmailPalette => EmailPalette::fromConfig($config))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'a value that is not a list' => ['dark', 'holds `light` and `dark` lists'],
    'a mode that is not a list' => [['light' => 'red'], 'palette.light` config is a list'],
    'an unknown token' => [['light' => ['accent' => '#000000']], "unknown token 'accent'"],
    'a short color' => [['light' => ['text' => '#000']], "light 'text' color must be a #rrggbb value"],
    'a color that is not a string' => [['dark' => ['divider' => 7]], "dark 'divider' color must be a #rrggbb value"],
]);

it('refuses a palette missing a token', function (): void {
    $light = EmailPalette::DEFAULT['light'];
    unset($light['divider']);

    new EmailPalette($light, EmailPalette::DEFAULT['dark']);
})->throws(InvalidArgumentException::class, "light 'divider' color must be a #rrggbb value");
