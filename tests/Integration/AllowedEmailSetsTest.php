<?php

declare(strict_types=1);

use Illuminate\Validation\ValidationException;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use Statamic\Fields\Fields;
use Statamic\Fields\Validator;
use UAMSWeb\Aether\EmailBuilder\Rules\AllowedEmailSets;
use UAMSWeb\Aether\EmailBuilder\Templates\EmailTemplate;
use UAMSWeb\Aether\EmailBuilder\Templates\TemplateBlueprints;

/**
 * A campaign save refuses an email set its template does not allow.
 *
 * @command  vendor/bin/pest tests/Integration/AllowedEmailSetsTest.php
 */

/**
 * A set node as the editor saves it.
 *
 * @param  string  $type  The set's handle.
 * @return array<string, mixed>
 */
function emailSetNode(string $type): array
{
    return ['type' => 'set', 'attrs' => ['id' => uniqid('set-'), 'values' => ['type' => $type]]];
}

/**
 * Validate values through a blueprint's fields, as a Control Panel save does.
 *
 * @param  array<string, mixed>  $contents  The blueprint's contents.
 * @param  array<string, mixed>  $values  The values to validate.
 * @return Blueprint The blueprint, for reading its fields afterwards.
 *
 * @throws ValidationException When a value fails its rules.
 */
function validateThroughBlueprint(array $contents, array $values): Blueprint
{
    $blueprint = new Blueprint;
    $blueprint->setHandle('campaign');
    $blueprint->setContents($contents);

    $filled = $blueprint->fields()->addValues($values);
    $validator = $filled instanceof Fields ? $filled->validator() : null;
    if (! $validator instanceof Validator) {
        throw new RuntimeException('The blueprint gave no validator.');
    }

    $validator->validate();

    return $blueprint;
}

/**
 * Validate content through a template's blueprint, as a Control Panel save does.
 *
 * @param  list<string>  $sets  The template's allowed sets.
 * @param  array<mixed>  $content  The email content value.
 * @return list<string> The messages for the content field, empty when it passed.
 */
function validateCampaignContent(array $sets, array $content): array
{
    // Validate through the blueprint the template's file holds
    $contents = TemplateBlueprints::contents(new EmailTemplate('event', 'Event', 'emails.layouts.event', $sets, 'default'), 1);

    try {
        validateThroughBlueprint($contents, ['title' => 'A campaign', TemplateBlueprints::CONTENT_FIELD => $content]);
    } catch (ValidationException $validationException) {
        // Keep the content field's messages
        $messages = [];
        $errors = $validationException->errors()[TemplateBlueprints::CONTENT_FIELD] ?? [];
        foreach (is_array($errors) ? $errors : [] as $message) {
            if (is_string($message)) {
                $messages[] = $message;
            }
        }

        return $messages;
    }

    return [];
}

it('refuses a saved set the template does not allow, naming it', function (): void {
    $messages = validateCampaignContent(['email_text'], [emailSetNode('email_text'), emailSetNode('email_spacer')]);

    expect($messages)->toBe(["The set 'email_spacer' is not one this template allows."]);
});

it('accepts content holding only allowed sets and text', function (): void {
    $paragraph = ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Hello']]];

    expect(validateCampaignContent(['email_text', 'email_heading'], [$paragraph, emailSetNode('email_text'), emailSetNode('email_heading')]))->toBe([]);
});

it('names each refused set once', function (): void {
    $messages = validateCampaignContent(['email_text'], [emailSetNode('email_spacer'), emailSetNode('email_spacer'), emailSetNode('email_image')]);

    expect($messages)->toBe([
        "The set 'email_spacer' is not one this template allows.",
        "The set 'email_image' is not one this template allows.",
    ]);
});

it('refuses a refused set nested inside another node', function (): void {
    $quote = ['type' => 'blockquote', 'content' => [emailSetNode('email_text'), emailSetNode('email_spacer')]];

    expect(validateCampaignContent(['email_text'], [$quote]))->toBe(["The set 'email_spacer' is not one this template allows."]);
});

it('refuses a set node with no type', function (): void {
    // Call the rule directly: Bard's own set rules read the type before any rule runs
    $failed = [];
    new AllowedEmailSets(['email_text'])->validate('body', [['type' => 'set', 'attrs' => ['id' => 'x', 'values' => []]]], function (string $message) use (&$failed): void {
        $failed[] = $message;
    });

    expect($failed)->toBe(["The set '(no type)' is not one this template allows."]);
});

it('accepts every email set on a field with no allowed list', function (): void {
    $blueprint = validateThroughBlueprint(
        ['fields' => [['handle' => 'body', 'field' => ['type' => 'aether_email_content']]]],
        ['body' => [emailSetNode('email_spacer')]],
    );

    // Expect the save above to pass, and the field to carry no set rule
    $field = $blueprint->field('body');
    $fieldRules = $field instanceof Field ? $field->rules() : [];
    $rules = is_array($fieldRules) ? ($fieldRules['body'] ?? []) : [];
    expect(array_filter(is_array($rules) ? $rules : [], fn (mixed $rule): bool => $rule instanceof AllowedEmailSets))->toBe([]);
});

it('leaves an empty or non-list value to the other rules', function (mixed $value): void {
    $failed = [];
    new AllowedEmailSets(['email_text'])->validate('body', $value, function (string $message) use (&$failed): void {
        $failed[] = $message;
    });

    expect($failed)->toBe([]);
})->with([
    'null' => [null],
    'a string' => ['<p>Hello</p>'],
    'a list holding a string' => [['not a node']],
]);
