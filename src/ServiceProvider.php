<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder;

use Statamic\Providers\AddonServiceProvider;

/**
 * Service provider for the add-on.
 *
 * The host application discovers it through `extra.laravel.providers` in
 * `composer.json`. It shares the {@see EmailSets} registry and fills it at boot.
 * Statamic finds the email content fieldtype, each set's fieldset and the
 * views in the add-on's `src` and `resources` folders, the last two under the
 * `aether-email-builder` namespace, so none is listed here.
 */
class ServiceProvider extends AddonServiceProvider
{
    /**
     * The Vite build of the Control Panel assets. `input` and `publicDirectory`
     * must match `vite.config.js`; the built files are committed under
     * `resources/dist`.
     *
     * @var array{input: list<string>, publicDirectory: string}
     */
    // A property default holds no executable line, so coverage reports each item as uncovered
    // although tests/Unit/ViteBuildTest.php pins the whole array against vite.config.js.
    // The one marker below removes all four item mutants, for that one reason.
    // check-mutate-ignore-breadth reports a marker that removes more than one, so it is recorded
    // in tests/mutate-ignore-breadth.baseline.json; remove that entry when the marker goes.
    // @pest-mutate-ignore: RemoveArrayItem
    protected $vite = [
        'input' => [
            'resources/js/cp.js',
            'resources/css/cp.css',
        ],
        'publicDirectory' => 'resources/dist',
    ];

    /**
     * Share one email set registry across the application.
     */
    #[\Override]
    public function register(): void
    {
        // Share one registry, so the fieldtype reads the sets the boot registered
        $this->app->singleton(EmailSets::class);
    }

    /**
     * Register the email sets the config leaves on.
     */
    public function bootAddon(): void
    {
        // Fill the email registry, leaving out the handles the config turns off
        $this->app->make(EmailSets::class)->register(config('aether-email-builder.email_blocks.disabled', []));
    }
}
