<?php

declare(strict_types=1);

use Illuminate\Validation\ValidationException;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Fields;
use Statamic\Fields\Validator;
use UAMSWeb\Aether\EmailBuilder\Brand\BrandValues;
use UAMSWeb\Aether\EmailBuilder\Compiler\CampaignCompiler;
use UAMSWeb\Aether\EmailBuilder\Compiler\CompiledCampaign;
use UAMSWeb\Aether\EmailBuilder\Compiler\CompiledEmail;
use UAMSWeb\Aether\EmailBuilder\MergeTags\MergeTag;
use UAMSWeb\Aether\EmailBuilder\MergeTags\MergeTagRegistry;
use UAMSWeb\Aether\EmailBuilder\Templates\EmailTemplate;
use UAMSWeb\Aether\EmailBuilder\Templates\EmailTemplateRegistry;
use UAMSWeb\Aether\EmailBuilder\Templates\TemplateBlueprints;

/**
 * Merge tags: refused at save time unless registered, compiled once as placeholders, and
 * filled per recipient with a fallback for a missing value.
 *
 * @command  vendor/bin/pest tests/Integration/MergeTagsTest.php
 */

/**
 * The messages a campaign save gives its content field, empty when it passed.
 *
 * @param  array<mixed>  $content  The email content value.
 * @return list<string>
 */
function mergeTagSaveMessages(array $content): array
{
    $blueprint = new Blueprint;
    $blueprint->setHandle('campaign');
    $blueprint->setContents(TemplateBlueprints::contents(new EmailTemplate('event', 'Event', 'emails.layouts.event', ['email_text', 'email_heading'], 'default'), 1));

    $filled = $blueprint->fields()->addValues(['title' => 'A campaign', TemplateBlueprints::CONTENT_FIELD => $content]);
    $validator = $filled instanceof Fields ? $filled->validator() : null;
    if (! $validator instanceof Validator) {
        throw new RuntimeException('The blueprint gave no validator.');
    }

    try {
        $validator->validate();
    } catch (ValidationException $validationException) {
        $errors = $validationException->errors()[TemplateBlueprints::CONTENT_FIELD] ?? [];

        return array_values(array_filter(is_array($errors) ? $errors : [], is_string(...)));
    }

    return [];
}

/**
 * Content holding a paragraph and a text set, each with its own text.
 *
 * @param  string  $paragraph  The paragraph's text.
 * @param  string  $set  The text set's text.
 * @return list<array<string, mixed>>
 */
function mergeTagContent(string $paragraph, string $set): array
{
    return [
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $paragraph]]],
        ['type' => 'set', 'attrs' => ['id' => 'text', 'values' => ['type' => 'email_text', 'text' => $set]]],
    ];
}

/**
 * The newsletter template compiled from blocks, with a subject.
 *
 * @param  list<array<string, mixed>>  $blocks  The blocks.
 * @param  string  $subject  The subject line.
 */
function mergeTagCompiled(array $blocks, string $subject = 'News'): CompiledCampaign
{
    $template = app(EmailTemplateRegistry::class)->find('newsletter') ?? throw new RuntimeException('The newsletter template is not registered.');

    return app(CampaignCompiler::class)->compileBlocks($template, $blocks, new BrandValues('Example Health'), $subject);
}

it('refuses a save using an unregistered merge tag, naming the tag and the field, once each', function (): void {
    $messages = mergeTagSaveMessages(mergeTagContent('Hello {{ last_name }}', 'Dear {{ last_name }}, from {{diagnosis}}'));

    expect($messages)->toBe([
        "The field 'email_builder' uses the merge tag '{{ last_name }}', which is not registered.",
        "The field 'email_builder' uses the merge tag '{{diagnosis}}', which is not registered.",
    ]);
});

it('accepts a save using only registered merge tags, written with or without spaces', function (): void {
    expect(mergeTagSaveMessages(mergeTagContent('Hello {{ first_name }}', 'From {{site_name}}')))->toBe([]);
});

it('compiles a registered tag once, as a placeholder in every part, and leaves no authored tag behind', function (): void {
    $campaign = mergeTagCompiled([['type' => 'email_text', 'text' => 'Hello {{ first_name }}, news from {{site_name}}.']], 'For {{ first_name }}');

    expect($campaign->subject)->toBe('For %%merge:first_name%%')
        ->and($campaign->html->html)->toContain('Hello %%merge:first_name%%, news from %%merge:site_name%%.')->not->toContain('{{')
        ->and($campaign->text)->toContain('Hello %%merge:first_name%%, news from %%merge:site_name%%.')
        ->and(substr_count($campaign->text, '%%merge:first_name%%'))->toBe(1);
});

it('fills every placeholder for a recipient, escaping the value in the HTML part only', function (): void {
    $campaign = mergeTagCompiled([['type' => 'email_text', 'text' => 'Hello {{ first_name }} from {{ site_name }}']], 'For {{ first_name }}');

    $filled = app(MergeTagRegistry::class)->fill($campaign, ['first_name' => 'Ana & Bo', 'site_name' => 'Example Health']);

    expect($filled->subject)->toBe('For Ana & Bo')
        ->and($filled->html->html)->toContain('Hello Ana &amp; Bo from Example Health')
        ->and($filled->text)->toContain('Hello Ana & Bo from Example Health');
    foreach ([$filled->subject, $filled->preheader, $filled->html->html, $filled->text] as $part) {
        expect($part)->not->toContain('%%merge:');
    }
});

it("gives a recipient with no value, an empty one or one that is not text the tag's fallback", function (mixed $value): void {
    $campaign = mergeTagCompiled([['type' => 'email_text', 'text' => 'Hello {{ first_name }}.']]);

    $filled = app(MergeTagRegistry::class)->fill($campaign, $value === 'absent' ? [] : ['first_name' => $value]);

    expect($filled->text)->toContain('Hello there.')->not->toContain('%%merge:')
        ->and($filled->html->html)->toContain('Hello there.');
})->with(['absent' => 'absent', 'empty' => '', 'blank' => '   ', 'an array' => [['x']], 'null' => null]);

it('refuses to fill a placeholder for a tag no longer registered, rather than leave it', function (): void {
    $registry = MergeTagRegistry::withDefaults();
    $campaign = new CompiledCampaign('News', '', new CompiledEmail('<p>%%merge:retired%%</p>'), '%%merge:retired%%');

    expect(fn (): CompiledCampaign => $registry->fill($campaign, []))->toThrow(InvalidArgumentException::class, "'{{ retired }}'");
});

it('takes a tag a host registers from its provider, at save and at fill', function (): void {
    app(MergeTagRegistry::class)->register(new MergeTag('department', "The recipient's department.", 'Cardiology', 'your department'));

    $campaign = mergeTagCompiled([['type' => 'email_text', 'text' => 'News for {{ department }}.']]);

    expect(mergeTagSaveMessages(mergeTagContent('{{ department }}', 'x')))->toBe([])
        ->and(app(MergeTagRegistry::class)->fill($campaign, ['department' => 'Pediatrics'])->text)->toContain('News for Pediatrics.')
        ->and(app(MergeTagRegistry::class)->fillSamples($campaign)->text)->toContain('News for Cardiology.');
});

it('refuses a tag with a malformed handle, or with no sample or fallback', function (string $handle, string $sample, string $fallback): void {
    expect(fn (): MergeTag => new MergeTag($handle, 'A tag.', $sample, $fallback))->toThrow(InvalidArgumentException::class);
})->with([
    'capitals' => ['First', 'Alex', 'there'],
    'a space' => ['first name', 'Alex', 'there'],
    'no sample' => ['first_name', ' ', 'there'],
    'no fallback' => ['first_name', 'Alex', ''],
]);

it('holds only the non-clinical defaults until a host adds more', function (): void {
    expect(array_keys(MergeTagRegistry::withDefaults()->all()))->toBe(['first_name', 'site_name']);
});

it('reads a tag split by a mark as one tag, at save and at compile', function (): void {
    $split = fn (string $inner): array => [['type' => 'paragraph', 'content' => [
        ['type' => 'text', 'text' => 'Hello {{ '],
        ['type' => 'text', 'marks' => [['type' => 'bold']], 'text' => $inner],
        ['type' => 'text', 'text' => ' }}'],
    ]]];

    expect(mergeTagSaveMessages($split('diagnosis')))->toBe(["The field 'email_builder' uses the merge tag '{{ diagnosis }}', which is not registered."])
        ->and(mergeTagSaveMessages($split('first_name')))->toBe([]);

    $campaign = mergeTagCompiled([['type' => 'email_text', 'text' => 'x']]);
    $html = app(MergeTagRegistry::class)->toPlaceholders('<p>Hello {{ <strong>first_name</strong> }}</p>');
    expect($html)->toBe('<p>Hello %%merge:first_name%%</p>')
        ->and($campaign->html->html)->not->toContain('{{');
});

it('refuses a tag in a link address, and a placeholder typed by hand', function (array $content, string $message): void {
    expect(mergeTagSaveMessages($content))->toContain($message);
})->with([
    'a link' => [[['type' => 'paragraph', 'content' => [['type' => 'text', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'https://example.com/?n={{first_name}}']]], 'text' => 'Survey']]]], "The field 'email_builder' has a merge tag in a link's address. A recipient's value would change the link, so write the tag in the link's text instead."],
    'a typed placeholder' => [mergeTagContent('Hello %%merge:first_name%%', 'x'), "The field 'email_builder' uses the merge tag '%%merge:first_name%%', which is not registered."],
]);

it('refuses an unregistered tag in the subject, the preheader and the title', function (string $field): void {
    $blueprint = new Blueprint;
    $blueprint->setHandle('campaign');
    $blueprint->setContents(TemplateBlueprints::contents(new EmailTemplate('event', 'Event', 'emails.layouts.event', ['email_text'], 'default'), 1));

    $filled = $blueprint->fields()->addValues(['title' => 'A campaign', 'subject' => 'News', $field => 'For {{ last_name }}']);
    $validator = $filled instanceof Fields ? $filled->validator() : null;
    if (! $validator instanceof Validator) {
        throw new RuntimeException('The blueprint gave no validator.');
    }

    expect(fn (): mixed => $validator->validate())->toThrow(ValidationException::class, "The field '{$field}' uses the merge tag '{{ last_name }}', which is not registered.");
})->with(['subject', 'preheader', 'title']);

it('fills a value with a line break as one line in the subject and preheader, and keeps it in the text', function (): void {
    $campaign = new CompiledCampaign('For %%merge:first_name%%', '%%merge:first_name%%', new CompiledEmail('<p>%%merge:first_name%%</p>'), '%%merge:first_name%%');

    $filled = app(MergeTagRegistry::class)->fill($campaign, ['first_name' => "Alex\r\nBcc: x@example.org"]);

    expect($filled->subject)->toBe('For Alex Bcc: x@example.org')
        ->and($filled->preheader)->toBe('Alex Bcc: x@example.org')
        ->and($filled->text)->toBe("Alex\r\nBcc: x@example.org");
});
