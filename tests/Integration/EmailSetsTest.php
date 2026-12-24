<?php

declare(strict_types=1);

use Statamic\Facades\Fieldset;
use Statamic\Fields\Field;
use Statamic\Fields\Fieldtype;
use UAMSWeb\Aether\EmailBuilder\EmailSets;
use UAMSWeb\Aether\EmailBuilder\ServiceProvider;
use UAMSWeb\Aether\PageBuilder\BlockRegistry;

/**
 * The email sets are registered in the add-on's own registry and offered only by the email field.
 *
 * @command  vendor/bin/pest tests/Integration/EmailSetsTest.php
 */

/**
 * The set handles a field offers, across its groups.
 *
 * @param  string  $type  The fieldtype handle.
 * @return list<string>
 */
function offeredSetHandles(string $type): array
{
    // Read the grouped sets the field's config holds
    $fieldtype = new Field('body', ['type' => $type])->fieldtype();
    if (! $fieldtype instanceof Fieldtype) {
        throw new RuntimeException("The {$type} fieldtype is not registered.");
    }

    $groups = $fieldtype->config('sets');
    if (! is_array($groups)) {
        throw new RuntimeException("The {$type} field holds no sets config.");
    }

    // Collect the handles of every group's sets
    $handles = [];
    foreach ($groups as $group) {
        $sets = is_array($group) && is_array($group['sets'] ?? null) ? $group['sets'] : [];
        foreach (array_keys($sets) as $handle) {
            $handles[] = (string) $handle;
        }
    }

    return $handles;
}

it('registers every email set in its own registry each under its fieldset in the add-on namespace', function (): void {
    $registry = app(EmailSets::class)->registry();

    // Expect the six starting sets, in the order they are declared
    expect($registry->handles(BlockRegistry::SET))->toBe(['email_heading', 'email_text', 'email_button', 'email_image', 'email_divider', 'email_spacer']);

    // Expect each set to import its fieldset from the add-on namespace
    $imports = [];
    foreach ($registry->grouped(BlockRegistry::SET) as $group) {
        $sets = is_array($group['sets'] ?? null) ? $group['sets'] : [];
        foreach ($sets as $handle => $set) {
            $imports[$handle] = is_array($set) ? ($set['fields'] ?? null) : null;
        }
    }

    expect($imports['email_heading'])->toBe([['import' => 'aether-email-builder::email_heading']])
        ->and($imports)->toHaveCount(6);
});

it('offers the email sets, and only them, in an email content field', function (): void {
    // Expect every email set, and no page builder set
    expect(offeredSetHandles('aether_email_content'))->toEqualCanonicalizing(array_keys(EmailSets::SETS));
});

it('offers no email set in a page builder article field', function (): void {
    $handles = offeredSetHandles('aether_article_with_sets');

    // Expect the page builder's own sets, so the field is read from a filled registry
    expect($handles)->not->toBeEmpty()
        // Expect none of the email sets among them
        ->and(array_intersect($handles, array_keys(EmailSets::SETS)))->toBe([])
        // Expect none in the shared registry either
        ->and(array_intersect(app(BlockRegistry::class)->handles(BlockRegistry::SET), array_keys(EmailSets::SETS)))->toBe([]);
});

it('defines a fieldset and a placeholder view for every email set', function (string $handle): void {
    // Expect the fieldset the set imports
    expect(Fieldset::find(EmailSets::fieldset($handle)))->not->toBeNull()
        // Expect the view a host can override by name
        ->and(view()->exists(EmailSets::view($handle)))->toBeTrue();
})->with(array_keys(EmailSets::SETS));

it('leaves a set named in email_blocks.disabled unregistered', function (): void {
    // Boot the provider against a fresh registry with one set turned off
    config(['aether-email-builder.email_blocks.disabled' => ['email_spacer']]);
    app()->instance(EmailSets::class, new EmailSets);
    new ServiceProvider(app())->bootAddon();

    // Expect every other set, and not the one turned off
    $handles = app(EmailSets::class)->registry()->handles(BlockRegistry::SET);
    expect($handles)->not->toContain('email_spacer')
        ->and($handles)->toHaveCount(5);
});

it('registers every set when the disabled config is not a list', function (mixed $disabled): void {
    $sets = new EmailSets;
    $sets->register($disabled);

    expect($sets->registry()->handles(BlockRegistry::SET))->toHaveCount(6);
})->with([
    'unset' => [null],
    'a string' => ['email_spacer'],
]);

it('matches disabled handles strictly', function (): void {
    $sets = new EmailSets;
    $sets->register([0, true]);

    // Expect no set turned off by a non-string entry
    expect($sets->registry()->handles(BlockRegistry::SET))->toHaveCount(6);
});

it('defaults the disabled list to empty', function (): void {
    expect(config('aether-email-builder.email_blocks.disabled'))->toBe([]);
});

it('shares one email set registry', function (): void {
    expect(app(EmailSets::class))->toBe(app(EmailSets::class));
});
