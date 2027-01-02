<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Tests;

use Composer\InstalledVersions;
use Illuminate\Foundation\Application;
use Statamic\Addons\Manifest;
use Statamic\Testing\AddonTestCase;
use UAMSWeb\Aether\EmailBuilder\ServiceProvider;
use UAMSWeb\Aether\EmailBuilder\Tests\Support\TemporaryPaths;
use UAMSWeb\Aether\PageBuilder\ServiceProvider as PageBuilderServiceProvider;

/**
 * Base class for the Integration suite: boots a minimal Statamic through
 * Orchestra Testbench with this add-on's provider registered.
 */
abstract class TestCase extends AddonTestCase
{
    /**
     * The add-on provider Statamic's test case registers before each test.
     *
     * @var string Class name of this add-on's service provider.
     */
    protected string $addonServiceProvider = ServiceProvider::class;

    /**
     * Remove the temporary files and directories the test wrote, whether it passed or failed.
     */
    #[\Override]
    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            TemporaryPaths::removeAll();
        }
    }

    /**
     * Give each parallel worker its own add-on manifest.
     *
     * Testbench's workers share one application skeleton, and Testbench gives each
     * its own `services.php` and `packages.php` but not Statamic's `addons.php`.
     * On Windows two workers rewriting that file at once can fail with "Access is
     * denied" (UAMS-Web/aether-logo-list#89). Statamic reads `STATAMIC_ADDONS_CACHE`
     * when its provider registers, so it is set on every boot before that:
     * Testbench calls this method ahead of registering providers, while
     * `getEnvironmentSetUp()` runs after they have registered.
     *
     * It also registers the page builder's provider, which a host discovers through
     * Composer but Testbench does not.
     *
     * @param  Application  $app  The application being configured.
     * @return array<int, class-string> The providers to register, in boot order.
     */
    #[\Override]
    protected function getPackageProviders($app)
    {
        // Point Statamic's add-on manifest at this worker's file, if any
        $manifest = self::addonsCachePath($_SERVER['TEST_TOKEN'] ?? null);
        if ($manifest !== null) {
            $_SERVER['STATAMIC_ADDONS_CACHE'] = $manifest;
        }

        // Boot the page builder beside the add-on, as a host that installs both does,
        // so its shared registry and fieldtypes are the ones a page field reads
        return [...parent::getPackageProviders($app), PageBuilderServiceProvider::class];
    }

    /**
     * Give each parallel worker its own license-check cache, after Statamic's
     * test case sets the shared one.
     *
     * Every authenticated Control Panel page asks Statamic's license check, which
     * takes a file lock in the `outpost` cache store. Statamic's `AddonTestCase`
     * points that store at one directory for every worker, so on Windows a worker
     * opening the lock file while another holds it fails with "Permission denied",
     * failing whichever test was rendering a page (UAMS-Web/aether-multisite-forms#126). A directory per worker
     * keeps the lock and the cached response apart, and still keeps the response
     * between tests, so the check does not reach the network on every test.
     *
     * Statamic sets the store here rather than in `defineEnvironment()`, which runs
     * first, so the override must follow the parent call. Statamic's test case also
     * writes the add-on manifest here, so the page builder is added to it after.
     *
     * @param  Application  $app  The application being configured.
     */
    #[\Override]
    protected function getEnvironmentSetUp($app): void
    {
        // Let Statamic's test case configure the environment first
        parent::getEnvironmentSetUp($app);

        // Point the license-check cache at this worker's directory, if any
        $path = self::outpostCachePath($_SERVER['TEST_TOKEN'] ?? null);
        if ($path !== null) {
            $app['config']->set('cache.stores.outpost.path', $path);
        }

        // List the page builder as an installed add-on beside this one, as a host's Composer
        // discovery does; Statamic's test case lists this add-on only, and an add-on missing
        // from the manifest never boots, so its fieldtypes and shipped sets would be absent
        $manifest = $app->make(Manifest::class);
        $manifest->manifest = [...($manifest->manifest ?? []), 'uams-web/aether-page-builder' => [
            'id' => 'uams-web/aether-page-builder',
            'slug' => null,
            'version' => InstalledVersions::getPrettyVersion('uams-web/aether-page-builder'),
            'namespace' => 'UAMSWeb\\Aether\\PageBuilder',
            'autoload' => 'src/',
            'provider' => PageBuilderServiceProvider::class,
        ]];
    }

    /**
     * The license-check cache directory for a parallel worker token, or null
     * outside a parallel run.
     *
     * @param  mixed  $token  The parallel worker token, or null outside a parallel run.
     * @return ?string The worker's cache directory, or null without a usable token.
     */
    public static function outpostCachePath(mixed $token): ?string
    {
        return is_string($token) || is_int($token) ? storage_path("framework/cache/outpost-data-{$token}") : null;
    }

    /**
     * The add-on manifest path for a parallel worker token, or null outside a
     * parallel run. It is relative to the application's base path, because
     * Statamic treats a Windows drive path as relative.
     *
     * @param  mixed  $token  The parallel worker token, or null outside a parallel run.
     * @return ?string The worker's manifest path, or null without a usable token.
     */
    public static function addonsCachePath(mixed $token): ?string
    {
        return is_string($token) || is_int($token) ? "bootstrap/cache/test_{$token}_addons.php" : null;
    }

    /**
     * Give the application an encryption key, which a Control Panel request
     * needs for its session, and register the REST and GraphQL routes.
     *
     * @param  Application  $app  The application being configured.
     */
    protected function defineEnvironment($app): void
    {
        // Set an encryption key for the session
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));

        // Statamic registers the REST and GraphQL routes while booting, and only when
        // enabled, so they are enabled here; which resources they expose, and the Pro
        // edition they require, are read per request and left to each test.
        $app['config']->set('statamic.api.enabled', true);
        $app['config']->set('statamic.graphql.enabled', true);

        // Write the template blueprints to this worker's own directory, so parallel workers never share one
        $app['config']->set('aether-email-builder.template_blueprint_directory', storage_path('framework/testing/aether-email-builder-blueprints-'.self::workerSuffix($_SERVER['TEST_TOKEN'] ?? null)));
    }

    /**
     * The suffix that gives a parallel worker its own directory, or `serial` for a run with no workers.
     *
     * @param  mixed  $token  The parallel worker token, or null outside a parallel run.
     */
    private static function workerSuffix(mixed $token): string
    {
        return is_string($token) || is_int($token) ? (string) $token : 'serial';
    }
}
