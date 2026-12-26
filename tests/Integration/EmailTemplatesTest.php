<?php

declare(strict_types=1);

use Illuminate\Testing\PendingCommand;
use Statamic\Facades\Blink;
use Statamic\Facades\Collection;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use Statamic\Fields\Fieldtype;
use UAMSWeb\Aether\EmailBuilder\Content\ContentSources;
use UAMSWeb\Aether\EmailBuilder\EmailSets;
use UAMSWeb\Aether\EmailBuilder\ServiceProvider;
use UAMSWeb\Aether\EmailBuilder\Templates\EmailTemplateRegistry;
use UAMSWeb\Aether\EmailBuilder\Templates\TemplateBlueprints;

/**
 * Email templates are registered once and served as the campaign collection's blueprints.
 *
 * @command  vendor/bin/pest tests/Integration/EmailTemplatesTest.php
 */

/**
 * Write the registered templates' blueprints again and forget what the request cached.
 */
function rewriteTemplateBlueprints(): void
{
    TemplateBlueprints::write(ServiceProvider::templateBlueprintDirectory(), app(EmailTemplateRegistry::class)->all());
    Blink::flush();
}

/**
 * The campaign collection's blueprints by handle, as its blueprint picker lists them.
 *
 * @return array<string, Blueprint>
 */
function campaignBlueprints(): array
{
    $listed = Collection::make(ServiceProvider::campaignCollection())->entryBlueprints();
    if (! is_iterable($listed)) {
        throw new RuntimeException('The campaign collection listed no blueprints.');
    }

    $blueprints = [];
    foreach ($listed as $blueprint) {
        if ($blueprint instanceof Blueprint) {
            $blueprints[(string) $blueprint->handle()] = $blueprint;
        }
    }

    return $blueprints;
}

/**
 * The set handles a campaign blueprint's content field offers.
 *
 * @param  Blueprint  $blueprint  The campaign blueprint.
 * @return list<string>
 */
function blueprintSetHandles(Blueprint $blueprint): array
{
    $field = $blueprint->field(TemplateBlueprints::CONTENT_FIELD);
    $fieldtype = $field instanceof Field ? $field->fieldtype() : null;
    if (! $fieldtype instanceof Fieldtype) {
        throw new RuntimeException('The blueprint has no email content field.');
    }

    $groups = $fieldtype->config('sets');
    $handles = [];
    foreach (is_array($groups) ? $groups : [] as $group) {
        foreach (is_array($group) && is_array($group['sets'] ?? null) ? array_keys($group['sets']) : [] as $handle) {
            $handles[] = (string) $handle;
        }
    }

    return $handles;
}

it('registers the newsletter template with every email set', function (): void {
    $newsletter = app(EmailTemplateRegistry::class)->find('newsletter');

    expect($newsletter?->label)->toBe('Newsletter')
        ->and($newsletter?->layout)->toBe('aether-email-builder::email.layouts.newsletter')
        ->and($newsletter?->sets)->toBe(array_keys(EmailSets::SETS))
        ->and($newsletter?->profile)->toBe('newsletter')
        ->and(view()->exists((string) $newsletter?->layout))->toBeTrue();
});

it('offers a template a provider registers in the registry and the campaign blueprint picker', function (): void {
    // Register a template as a host provider would
    app(EmailTemplateRegistry::class)->register('event', 'Event invitation', 'emails.layouts.event', ['email_heading', 'email_button']);
    rewriteTemplateBlueprints();

    // Expect it in the registry, and beside the newsletter in the picker, in registration order
    expect(app(EmailTemplateRegistry::class)->has('event'))->toBeTrue()
        ->and(array_keys(campaignBlueprints()))->toBe(['newsletter', 'event'])
        ->and(campaignBlueprints()['event']->title())->toBe('Event invitation');
});

it('registers the templates a site lists in its config', function (): void {
    config(['aether-email-builder.templates' => [
        'memo' => ['label' => 'Memo', 'layout' => 'emails.layouts.memo', 'sets' => ['email_text']],
    ]]);
    new ServiceProvider(app())->bootAddon();
    Blink::flush();

    // Expect the template with the default profile, and its blueprint in the picker
    expect(app(EmailTemplateRegistry::class)->find('memo')?->profile)->toBe('default')
        ->and(array_keys(campaignBlueprints()))->toContain('memo');
});

it('offers exactly a template allowed sets in its blueprint', function (): void {
    app(EmailTemplateRegistry::class)->register('event', 'Event invitation', 'emails.layouts.event', ['email_button', 'email_heading']);
    rewriteTemplateBlueprints();

    // Expect the two allowed sets and no other, and every set in the newsletter
    expect(blueprintSetHandles(campaignBlueprints()['event']))->toEqualCanonicalizing(['email_heading', 'email_button'])
        ->and(blueprintSetHandles(campaignBlueprints()['newsletter']))->toEqualCanonicalizing(array_diff(array_keys(EmailSets::SETS), ContentSources::SETS));
});

it('refuses a template that names an unknown set, naming the set', function (): void {
    app(EmailTemplateRegistry::class)->register('event', 'Event', 'emails.layouts.event', ['email_heading', 'email_marquee']);
})->throws(InvalidArgumentException::class, "names the set 'email_marquee'");

it('refuses a template that names a set the page builder list turns off, naming the set', function (): void {
    config(['aether-page-builder.sets.disabled' => ['email_spacer']]);

    app(EmailTemplateRegistry::class)->register('event', 'Event', 'emails.layouts.event', ['email_spacer']);
})->throws(InvalidArgumentException::class, "names the set 'email_spacer'");

it('refuses a template that names a set email_blocks.disabled leaves unregistered, naming the set', function (): void {
    // Register the sets again with one turned off, as a site's config does
    config(['aether-email-builder.email_blocks.disabled' => ['email_divider']]);
    new ServiceProvider(app())->register();

    app(EmailTemplateRegistry::class)->register('event', 'Event', 'emails.layouts.event', ['email_divider']);
})->throws(InvalidArgumentException::class, "names the set 'email_divider'");

it('refuses a malformed template', function (string $handle, string $label, string $layout, array $sets, string $profile, string $message): void {
    expect(fn () => app(EmailTemplateRegistry::class)->register($handle, $label, $layout, $sets, $profile))
        ->toThrow(InvalidArgumentException::class, $message);
})->with([
    'a handle with a capital' => ['Event', 'Event', 'x', ['email_text'], 'default', "got 'Event'"],
    'a handle already taken' => ['newsletter', 'Again', 'x', ['email_text'], 'default', 'already registered'],
    'an empty label' => ['event', ' ', 'x', ['email_text'], 'default', 'needs a label'],
    'an empty layout' => ['event', 'Event', '', ['email_text'], 'default', 'needs a layout'],
    'an empty profile' => ['event', 'Event', 'x', ['email_text'], '', 'needs a profile'],
    'no set' => ['event', 'Event', 'x', [], 'default', 'allows no email set'],
    'a set that is not a string' => ['event', 'Event', 'x', [7], 'default', "names the set '7'"],
]);

it('refuses a configured template missing a part', function (mixed $templates): void {
    config(['aether-email-builder.templates' => $templates]);

    new ServiceProvider(app())->bootAddon();
})->throws(InvalidArgumentException::class)->with([
    'a list that is not an array' => ['event'],
    'an entry with no sets' => [['event' => ['label' => 'Event', 'layout' => 'x']]],
]);

it('leaves the newsletter to a template the site registered under its handle', function (): void {
    // Give the provider a registry already holding the site's own newsletter
    $templates = new EmailTemplateRegistry(app(EmailSets::class));
    $templates->register('newsletter', 'Site newsletter', 'emails.layouts.newsletter', ['email_text']);

    app()->instance(EmailTemplateRegistry::class, $templates);

    new ServiceProvider(app())->bootAddon();

    expect($templates->find('newsletter')?->label)->toBe('Site newsletter');
});

it('lists each template with its handle, layout view and allowed sets', function (): void {
    app(EmailTemplateRegistry::class)->register('event', 'Event invitation', 'emails.layouts.event', ['email_heading', 'email_button'], 'events');

    $command = $this->artisan('aether-email-builder:templates');
    if (! $command instanceof PendingCommand) {
        throw new RuntimeException('The command ran without a pending command to assert on.');
    }

    $command->expectsTable(['Handle', 'Label', 'Layout', 'Allowed sets', 'Profile'], [
        ['newsletter', 'Newsletter', 'aether-email-builder::email.layouts.newsletter', implode(', ', array_keys(EmailSets::SETS)), 'newsletter'],
        ['event', 'Event invitation', 'emails.layouts.event', 'email_heading, email_button', 'events'],
    ])->assertSuccessful();
});

it('removes the blueprint of a template that is no longer registered', function (): void {
    $directory = ServiceProvider::templateBlueprintDirectory();
    file_put_contents($directory.'/retired.yaml', TemplateBlueprints::MARKER."\ntitle: Retired\n");

    rewriteTemplateBlueprints();

    expect(is_file($directory.'/retired.yaml'))->toBeFalse()
        ->and(is_file($directory.'/newsletter.yaml'))->toBeTrue();
});

it('leaves an unchanged blueprint file in place', function (): void {
    $path = ServiceProvider::templateBlueprintDirectory().'/newsletter.yaml';
    touch($path, 1_000_000_000);
    clearstatcache();

    rewriteTemplateBlueprints();
    clearstatcache();

    expect(filemtime($path))->toBe(1_000_000_000);
});

it('serves the campaign collection named in the config', function (): void {
    config(['aether-email-builder.campaign_collection' => 'mailings']);
    new ServiceProvider(app())->bootAddon();
    Blink::flush();

    expect(ServiceProvider::campaignCollection())->toBe('mailings')
        ->and(array_keys(campaignBlueprints()))->toContain('newsletter');
});

it('boots with a set turned off, leaving it out of the newsletter', function (string $key): void {
    // Turn the spacer off, then register and boot the provider as a site's boot does
    config([$key => ['email_spacer']]);
    $provider = new ServiceProvider(app());
    $provider->register();
    $provider->bootAddon();

    expect(app(EmailTemplateRegistry::class)->find('newsletter')?->sets)
        ->toBe(array_values(array_diff(array_keys(EmailSets::SETS), ['email_spacer'])));
})->with([
    'the add-on list' => ['aether-email-builder.email_blocks.disabled'],
    'the page builder list' => ['aether-page-builder.sets.disabled'],
]);

it('leaves the newsletter out when every set is turned off', function (): void {
    config(['aether-email-builder.email_blocks.disabled' => array_keys(EmailSets::SETS)]);
    $provider = new ServiceProvider(app());
    $provider->register();
    $provider->bootAddon();

    expect(app(EmailTemplateRegistry::class)->all())->toBe([]);
});

it('lets a configured template replace the newsletter', function (): void {
    config(['aether-email-builder.templates' => [
        'newsletter' => ['label' => 'Site newsletter', 'layout' => 'emails.layouts.newsletter', 'sets' => ['email_text']],
    ]]);
    $provider = new ServiceProvider(app());
    $provider->register();
    $provider->bootAddon();

    expect(app(EmailTemplateRegistry::class)->find('newsletter')?->label)->toBe('Site newsletter');
});

it('leaves a file it did not write in the blueprint directory', function (): void {
    $path = ServiceProvider::templateBlueprintDirectory().'/host_own.yaml';
    file_put_contents($path, "title: Host\n");

    rewriteTemplateBlueprints();

    expect(is_file($path))->toBeTrue();
    unlink($path);
});

it('writes no blueprint while Statamic is still booting', function (): void {
    // Empty the directory, then boot the add-on as Statamic does, before it has finished
    $directory = ServiceProvider::templateBlueprintDirectory();
    array_map(unlink(...), glob($directory.'/*.yaml') ?: []);
    app()->offsetUnset('statamic.booted');

    new ServiceProvider(app())->bootAddon();
    $written = glob($directory.'/*.yaml') ?: [];
    app()->instance('statamic.booted', true);

    expect($written)->toBe([]);
});
