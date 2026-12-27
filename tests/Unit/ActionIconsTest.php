<?php

declare(strict_types=1);

/**
 * Every action names an icon that Statamic ships, since the menu shows none for a name it does not know.
 *
 * @command  vendor/bin/pest tests/Unit/ActionIconsTest.php
 */
it('gives every action an icon that Statamic ships', function (string $action): void {
    /** @var class-string $class */
    $class = 'UAMSWeb\Aether\EmailBuilder\Actions\\'.$action;
    $icon = new ReflectionClass($class)->getDefaultProperties()['icon'] ?? null;

    expect($icon)->toBeString()
        ->and(dirname(__DIR__, 2).'/vendor/statamic/cms/resources/svg/icons/'.(is_string($icon) ? $icon : '').'.svg')->toBeFile();
})->with(function (): array {
    $actions = array_map(fn (string $file): string => basename($file, '.php'), glob(dirname(__DIR__, 2).'/src/Actions/*.php') ?: []);

    // The base class the actions share names no icon of its own
    return array_values(array_diff($actions, ['CampaignAction']));
});
