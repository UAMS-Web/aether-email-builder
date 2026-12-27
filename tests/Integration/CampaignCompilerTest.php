<?php

declare(strict_types=1);

use Illuminate\Validation\ValidationException;
use Statamic\Entries\Entry as EntryObject;
use Statamic\Facades\Blink;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use Statamic\Fields\Fields;
use Statamic\Fields\Validator;
use Statamic\Fields\Value;
use Statamic\Fields\Values;
use Statamic\Sites\Site as SiteObject;
use Statamic\Sites\Sites;
use UAMSWeb\Aether\EmailBuilder\Brand\BrandValues;
use UAMSWeb\Aether\EmailBuilder\Compiler\CampaignCompiler;
use UAMSWeb\Aether\EmailBuilder\Templates\EmailTemplate;
use UAMSWeb\Aether\EmailBuilder\Templates\EmailTemplateRegistry;
use UAMSWeb\Aether\EmailBuilder\Templates\TemplateBlueprints;

/**
 * A campaign compiles to an HTML part and a plain-text part, with the header and footer from the sending site.
 *
 * The golden files under tests/Fixtures/email are the compiled output, byte for
 * byte. After a deliberate change to the output, write them again with
 * `AEB_WRITE_GOLDEN=1 vendor/bin/pest tests/Integration/CampaignCompilerTest.php`
 * and review the diff before committing it.
 *
 * @command  vendor/bin/pest tests/Integration/CampaignCompilerTest.php
 */

/**
 * The brand values of a site that is part of a parent entity.
 */
function campaignBrand(): BrandValues
{
    return new BrandValues(
        siteName: 'Example Health',
        logoUrl: 'https://example.com/logo.png',
        logoAlt: 'Example Health logo',
        parentName: 'Example University',
        postalAddress: ['100 Main Street', 'Springfield, AR 72000'],
        postalAddressSource: 'the brand config',
        notices: ['Example Health does not discriminate on the basis of race, color, national origin, age, disability or sex.'],
    );
}

/**
 * The newsletter template.
 */
function campaignTemplate(): EmailTemplate
{
    $template = app(EmailTemplateRegistry::class)->find('newsletter');
    if (! $template instanceof EmailTemplate) {
        throw new RuntimeException('The newsletter template is not registered.');
    }

    return $template;
}

/**
 * A campaign entry on the newsletter blueprint, built in memory and never saved.
 *
 * The collection is put where Statamic looks a collection up first, so nothing is
 * written to the content directory the parallel workers share.
 *
 * @param  array<string, mixed>  $data  The entry's data.
 */
function campaignEntry(array $data): EntryObject
{
    $collection = Collection::make('campaigns');
    Blink::put('collection-campaigns', $collection);

    $entry = Entry::make();
    if (! $entry instanceof EntryObject) {
        throw new RuntimeException('Statamic made no entry.');
    }

    $entry->collection($collection);
    $entry->blueprint('newsletter');
    $entry->data($data);

    return $entry;
}

/**
 * The handle of the current site.
 */
function campaignCurrentSite(): ?string
{
    $site = Site::current();

    $handle = $site instanceof SiteObject ? $site->handle() : null;

    return is_string($handle) ? $handle : null;
}

/**
 * The blocks of a campaign entry's content.
 *
 * @param  EntryObject  $entry  The campaign.
 * @return list<array<string, mixed>>
 */
function campaignBlocks(EntryObject $entry): array
{
    $content = $entry->augmentedValue(TemplateBlueprints::CONTENT_FIELD);

    return CampaignCompiler::blocks($content instanceof Value ? $content->value() : null);
}

/**
 * An entry's data as an array.
 *
 * @param  EntryObject  $entry  The entry.
 * @return array<mixed>
 */
function campaignData(EntryObject $entry): array
{
    $data = $entry->data();

    return $data instanceof Illuminate\Support\Collection ? $data->all() : [];
}

/**
 * The editor's saved content: a paragraph with a link, then one of each set.
 *
 * @return list<array<string, mixed>>
 */
function campaignContent(): array
{
    $set = fn (string $id, array $values): array => ['type' => 'set', 'attrs' => ['id' => $id, 'values' => $values]];

    return [
        ['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => 'Welcome to the '],
            ['type' => 'text', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'https://example.com/spring']]], 'text' => 'spring issue'],
            ['type' => 'text', 'text' => '.'],
        ]],
        $set('heading', ['type' => 'email_heading', 'text' => 'Clinic hours', 'level' => 'h2']),
        $set('text', ['type' => 'email_text', 'text' => "Open weekdays.\n\nClosed on holidays."]),
        $set('button', ['type' => 'email_button', 'label' => 'See the hours', 'url' => 'https://example.com/hours']),
        $set('image', ['type' => 'email_image', 'url' => 'https://example.com/clinic.png', 'alt' => 'The clinic entrance']),
        $set('divider', ['type' => 'email_divider']),
        $set('spacer', ['type' => 'email_spacer', 'height' => 24]),
    ];
}

/**
 * Compare compiled output with a golden file, or write the file when AEB_WRITE_GOLDEN is set.
 *
 * @param  string  $file  The golden file's name.
 * @param  string  $output  The compiled output.
 */
function expectCampaignGolden(string $file, string $output): void
{
    $path = __DIR__.'/../Fixtures/email/'.$file;
    if (getenv('AEB_WRITE_GOLDEN') !== false) {
        file_put_contents($path, $output);
    }

    $golden = file_get_contents($path);
    if ($golden === false) {
        throw new RuntimeException("The golden file {$file} cannot be read.");
    }

    // Compare with line endings made alike, so a checkout's line endings do not matter
    expect(str_replace("\r\n", "\n", $output))->toBe(str_replace("\r\n", "\n", $golden));
}

it('compiles the newsletter template to its golden HTML and text', function (): void {
    $compiler = app(CampaignCompiler::class);
    $blocks = campaignBlocks(campaignEntry(['email_builder' => campaignContent()]));
    $campaign = $compiler->compileBlocks(campaignTemplate(), $blocks, campaignBrand(), 'Spring news', 'Clinic hours and more');

    expectCampaignGolden('newsletter.html', $campaign->html->html);
    expectCampaignGolden('newsletter.txt', $campaign->text);
});

it('compiles a campaign entry from its subject, preheader and content, storing nothing on it', function (): void {
    config(['aether-email-builder.brand.default' => ['postal_address' => ['100 Main Street']]]);
    $entry = campaignEntry(['title' => 'Spring', 'subject' => 'Spring news', 'preheader' => 'Clinic hours', 'email_builder' => campaignContent()]);
    $before = campaignData($entry);

    $campaign = app(CampaignCompiler::class)->compile($entry);

    expect($campaign->subject)->toBe('Spring news')
        ->and($campaign->preheader)->toBe('Clinic hours')
        ->and($campaign->html->html)->toContain('<title>Spring news</title>')
        ->and($campaign->html->html)->toContain('Clinic hours</h2>')
        ->and($campaign->html->html)->toContain('<a href="https://example.com/spring?utm_source=newsletter&amp;utm_medium=email&amp;utm_campaign=campaign"')
        ->and($campaign->text)->toContain("Clinic hours\n\nOpen weekdays.\n\nClosed on holidays.")
        ->and($campaign->text)->toContain('spring issue (https://example.com/spring?utm_source=newsletter&utm_medium=email&utm_campaign=campaign)')
        ->and(campaignData($entry))->toBe($before)
        ->and($before)->toHaveKeys(['title', 'subject', 'preheader', 'email_builder'])
        ->and($entry->id())->toBeNull();
});

it('falls back to the title for a campaign with no subject', function (): void {
    $campaign = app(CampaignCompiler::class)->compile(campaignEntry(['title' => 'Spring', 'email_builder' => campaignContent()]));

    expect($campaign->subject)->toBe('Spring');
});

it('takes the header and footer from the site, whatever the campaign holds', function (): void {
    config(['aether-email-builder.brand.default' => ['logo_url' => 'https://example.com/logo.png', 'parent_name' => 'Example University', 'postal_address' => '100 Main Street']]);
    $tried = campaignEntry(['subject' => 'News', 'email_builder' => campaignContent(), 'site_name' => 'Other', 'logo_url' => 'https://evil.example/logo.png', 'postal_address' => '', 'parent_name' => '', 'unsubscribe' => '', 'footer' => '']);

    $plain = app(CampaignCompiler::class)->compile(campaignEntry(['subject' => 'News', 'email_builder' => campaignContent()]))->html->html;
    $tried = app(CampaignCompiler::class)->compile($tried)->html->html;

    expect($tried)->toBe($plain)
        ->and($plain)->toContain('<img class="aeb-logo" src="https://example.com/logo.png" alt=""')
        ->and($plain)->toContain('<p class="aeb-site-name"')
        ->and($plain)->toContain('>Example University</p>')
        ->and($plain)->toContain('Laravel<br>100 Main Street</p>')
        ->and($plain)->toContain('<a href="[unsubscribe]"');
});

it('shows a parent entity by its lockup when it has one', function (): void {
    $brand = new BrandValues('Example Health', parentName: 'Example University', parentLogoUrl: 'https://example.com/parent.png');
    $html = app(CampaignCompiler::class)->compileBlocks(campaignTemplate(), [], $brand, 'News')->html->html;

    expect($html)->toContain('<img class="aeb-logo" src="https://example.com/parent.png" alt="Example University"')
        ->and($html)->not->toContain('class="aeb-logo" src="" ');
});

it('leaves the logo without alternative text when that would only repeat the name under it', function (string $logoAlt, string $written): void {
    $brand = new BrandValues(siteName: 'Smith & Example Health', logoUrl: 'https://example.com/logo.png', logoAlt: $logoAlt, postalAddress: ['100 Main Street']);
    $html = app(CampaignCompiler::class)->compileBlocks(campaignTemplate(), [], $brand, 'News')->html->html;

    expect($html)->toContain('src="https://example.com/logo.png" alt="'.$written.'"')
        ->and($html)->toMatch('#<p class="aeb-site-name"[^>]*>Smith &amp; Example Health</p>#');
})->with([
    'no text' => ['', ''],
    'the site name' => ['Smith & Example Health', ''],
    'the site name with spaces around it' => [' Smith & Example Health ', ''],
    'a text of its own' => ['A blue tree', 'A blue tree'],
]);

it('leaves the address out of a site that has none, keeping the sender and the unsubscribe link', function (): void {
    $campaign = app(CampaignCompiler::class)->compileBlocks(campaignTemplate(), [], new BrandValues('Example Health'), 'News');

    expect($campaign->html->html)->toContain('margin-top: 16px;">Example Health</p>')
        ->and($campaign->html->html)->toContain('<a href="[unsubscribe]"')
        ->and($campaign->text)->toEndWith("Example Health\n\nUnsubscribe: [unsubscribe]\n");
});

it('writes the configured unsubscribe placeholder in both parts', function (): void {
    config(['aether-email-builder.unsubscribe_placeholder' => '{{unsubscribe_url}}']);
    $campaign = app(CampaignCompiler::class)->compileBlocks(campaignTemplate(), [], campaignBrand(), 'News');

    expect($campaign->html->html)->toContain('<a href="{{unsubscribe_url}}"')
        ->and($campaign->text)->toContain('Unsubscribe: {{unsubscribe_url}}');
});

it('refuses a blank unsubscribe placeholder', function (mixed $placeholder): void {
    config(['aether-email-builder.unsubscribe_placeholder' => $placeholder]);

    app(CampaignCompiler::class);
})->with([' ', 7])->throws(InvalidArgumentException::class, 'unsubscribe_placeholder');

it('escapes the brand values', function (): void {
    $brand = new BrandValues('A & <b>', parentName: '<i>', postalAddress: ['<script>x</script>'], notices: ['"quoted" & <u>']);
    $html = app(CampaignCompiler::class)->compileBlocks(campaignTemplate(), [], $brand, 'News')->html->html;

    expect($html)->not->toContain('<b>')
        ->and($html)->not->toContain('<i>')
        ->and($html)->not->toContain('<u>')
        ->and($html)->not->toContain('<script>')
        ->and($html)->toContain('A &amp; &lt;b&gt;');
});

it('refuses a logo address that is not a web address', function (): void {
    app(CampaignCompiler::class)->compileBlocks(campaignTemplate(), [], new BrandValues('Example', logoUrl: 'javascript:alert(1)'), 'News');
})->throws(InvalidArgumentException::class, 'is not an absolute http, https address');

it('refuses an image with no alternative text', function (string $alt): void {
    app(CampaignCompiler::class)->compileBlocks(campaignTemplate(), [['type' => 'email_image', 'url' => 'https://example.com/a.png', 'alt' => $alt]], campaignBrand(), 'News');
})->with(['', '   '])->throws(InvalidArgumentException::class, 'Block 0, an image, has no alternative text.');

it('refuses an entry whose blueprint is not a registered template', function (): void {
    $collection = Collection::make('pages');
    Blink::put('collection-pages', $collection);
    $entry = Entry::make();
    if (! $entry instanceof EntryObject) {
        throw new RuntimeException('Statamic made no entry.');
    }

    $entry->collection($collection);
    $entry->data(['title' => 'About']);

    app(CampaignCompiler::class)->compile($entry);
})->throws(InvalidArgumentException::class, "The unsaved campaign uses the blueprint 'page', which is not a registered email template.");

it('refuses rich text holding an element the editor does not offer', function (string $html, string $element): void {
    expect(fn (): string => app(CampaignCompiler::class)->compileBlocks(campaignTemplate(), [['type' => 'text', 'text' => $html]], campaignBrand(), 'News')->html->html)
        ->toThrow(InvalidArgumentException::class, "Block 0's rich text holds a <{$element}> element");
})->with([
    'an image' => ['<p><img src="https://example.com/track.gif"></p>', 'img'],
    'an image in capitals' => ['<p><IMG SRC="https://example.com/track.gif"></p>', 'img'],
    'a heading' => ['<h2>Hi</h2>', 'h2'],
    'a table' => ['<table><tr><td>x</td></tr></table>', 'table'],
    'code' => ['<pre><code>x</code></pre>', 'pre'],
]);

it('refuses an image node saved in the rich text outside the editor', function (): void {
    $content = [['type' => 'paragraph', 'content' => [['type' => 'image', 'attrs' => ['src' => 'https://example.com/track.gif']]]]];

    app(CampaignCompiler::class)->compile(campaignEntry(['subject' => 'News', 'email_builder' => $content]));
})->throws(InvalidArgumentException::class, 'rich text holds a <img> element');

it('keeps the formatting the editor offers', function (): void {
    $html = '<p><strong>Bold</strong> <em>italic</em> <a href="https://example.com/">link</a><br>line</p><ul><li><p>One</p></li></ul><ol><li><p>Two</p></li></ol>';
    $compiled = app(CampaignCompiler::class)->compileBlocks(campaignTemplate(), [['type' => 'text', 'text' => $html]], campaignBrand(), 'News')->html->html;

    expect($compiled)->toContain('<strong>Bold</strong>')
        ->and($compiled)->toContain('<ol>');
});

it('reads the subject and preheader a localization inherits from its origin', function (): void {
    $origin = campaignEntry(['title' => 'Spring', 'subject' => 'Spring news', 'preheader' => 'Clinic hours', 'email_builder' => campaignContent()]);
    $origin->id('campaign-origin');

    $localization = campaignEntry(['email_builder' => campaignContent()]);
    $localization->id('campaign-localization');
    $localization->origin($origin);

    // Put the origin where Statamic looks it up first, as it is never saved
    Blink::put('origin-Entry-campaign-localization', $origin);

    $campaign = app(CampaignCompiler::class)->compile($localization);

    expect($campaign->subject)->toBe('Spring news')
        ->and($campaign->preheader)->toBe('Clinic hours');
});

it("links an entry to its localization in the campaign's site, whatever site is current, and puts the current site back", function (string $current): void {
    Site::setSites([
        'en' => ['name' => 'English', 'url' => 'https://a.example.org/', 'locale' => 'en_US'],
        'news' => ['name' => 'News', 'url' => 'https://b.example.org/', 'locale' => 'en_US'],
    ]);
    $linked = Mockery::mock(EntryObject::class);
    foreach (['en', 'news'] as $handle) {
        $localization = Mockery::mock(EntryObject::class);
        $localization->shouldReceive('url')->andReturn("/{$handle}-clinic-hours");
        $linked->shouldReceive('in')->with($handle)->andReturn($localization);
    }
    Entry::partialMock()->shouldReceive('find')->with('aeb-linked')->andReturn($linked);

    $campaign = campaignEntry(['title' => 'Spring', 'email_builder' => [
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'statamic://entry::aeb-linked']]], 'text' => 'the clinic hours']]],
    ]]);
    $campaign->locale('news');
    Site::setCurrent($current);

    $text = app(CampaignCompiler::class)->compile($campaign)->text;

    expect($text)->toContain('https://b.example.org/news-clinic-hours?')->not->toContain('en-clinic-hours')
        ->and(campaignCurrentSite())->toBe($current);
})->with(['another site current' => 'en', "the campaign's site current" => 'news']);

it("leaves a current site the request's address decides unpinned, when the campaign is on that site", function (): void {
    Site::setSites([
        'en' => ['name' => 'English', 'url' => 'https://a.example.org/', 'locale' => 'en_US'],
        'news' => ['name' => 'News', 'url' => 'https://b.example.org/', 'locale' => 'en_US'],
    ]);
    $address = 'https://a.example.org/';
    app(Sites::class)->resolveCurrentUrlUsing(function () use (&$address): string {
        return $address;
    });

    app(CampaignCompiler::class)->compile(campaignEntry(['title' => 'Spring', 'email_builder' => campaignContent()]));

    $address = 'https://b.example.org/';

    expect(campaignCurrentSite())->toBe('news');
});

it("writes the site's language as a language tag", function (string $lang, string $tag): void {
    Site::setSites(['en' => ['name' => 'English', 'url' => 'https://a.example.org/', 'locale' => 'en_US', 'lang' => $lang]]);

    $html = app(CampaignCompiler::class)->compile(campaignEntry(['title' => 'Spring', 'email_builder' => campaignContent()]))->html->html;

    expect($html)->toContain("<html lang=\"{$tag}\"");
})->with(['a regional translation' => ['en_US', 'en-US'], 'a plain language' => ['en', 'en']]);

it('refuses a site language that is not a language tag', function (): void {
    Site::setSites(['en' => ['name' => 'English', 'url' => 'https://a.example.org/', 'locale' => 'en_US', 'lang' => 'en" onload="x']]);

    app(CampaignCompiler::class)->compile(campaignEntry(['title' => 'Spring', 'email_builder' => campaignContent()]));
})->throws(InvalidArgumentException::class, 'is not a language tag');

it('puts the current site back when reading the content throws', function (): void {
    Site::setSites([
        'en' => ['name' => 'English', 'url' => 'https://a.example.org/', 'locale' => 'en_US'],
        'news' => ['name' => 'News', 'url' => 'https://b.example.org/', 'locale' => 'en_US'],
    ]);
    $linked = Mockery::mock(EntryObject::class);
    $linked->shouldReceive('in')->andThrow(new RuntimeException('The linked entry could not be read.'));
    Entry::partialMock()->shouldReceive('find')->with('aeb-linked')->andReturn($linked);

    $campaign = campaignEntry(['title' => 'Spring', 'email_builder' => [
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'statamic://entry::aeb-linked']]], 'text' => 'the clinic hours']]],
    ]]);
    $campaign->locale('news');
    Site::setCurrent('en');

    expect(fn (): mixed => app(CampaignCompiler::class)->compile($campaign))->toThrow(RuntimeException::class, 'The linked entry could not be read.')
        ->and(campaignCurrentSite())->toBe('en');
});

it('reads the content field into blocks, refusing a chunk that is not one', function (): void {
    expect(CampaignCompiler::blocks(null))->toBe([])
        ->and(CampaignCompiler::blocks([['type' => 'text', 'text' => '<p>Hi</p>'], new Values(['type' => 'email_divider'])]))
        ->toBe([['type' => 'text', 'text' => '<p>Hi</p>'], ['type' => 'email_divider']])
        ->and(fn (): array => CampaignCompiler::blocks(['loose text']))->toThrow(InvalidArgumentException::class, 'Block 0 of the campaign content is not a block.')
        ->and(fn (): array => CampaignCompiler::blocks('text'))->toThrow(InvalidArgumentException::class, 'is not a list of blocks');
});

it('refuses to save an image without alternative text unless it is decorative', function (): void {
    $blueprint = new Blueprint;
    $blueprint->setHandle('newsletter');
    $blueprint->setContents(TemplateBlueprints::contents(campaignTemplate(), 1));

    $image = ['type' => 'set', 'attrs' => ['id' => 'image', 'values' => ['type' => 'email_image', 'url' => 'https://example.com/a.png', 'alt' => '']]];

    $filled = $blueprint->fields()->addValues(['title' => 'Spring', 'subject' => 'News', TemplateBlueprints::CONTENT_FIELD => [$image]]);
    $validator = $filled instanceof Fields ? $filled->validator() : null;
    if (! $validator instanceof Validator) {
        throw new RuntimeException('The blueprint gave no validator.');
    }

    expect(fn () => $validator->validate())->toThrow(ValidationException::class, 'Write the alternative text, or mark the image decorative if it adds nothing a reader needs.');

    // Expect a decorative image to save with its alternative text empty
    $decorative = ['type' => 'set', 'attrs' => ['id' => 'image', 'values' => ['type' => 'email_image', 'url' => 'https://example.com/a.png', 'alt' => '', 'decorative' => true]]];
    $filled = $blueprint->fields()->addValues(['title' => 'Spring', 'subject' => 'News', TemplateBlueprints::CONTENT_FIELD => [$decorative]]);
    $validator = $filled instanceof Fields ? $filled->validator() : null;
    if (! $validator instanceof Validator) {
        throw new RuntimeException('The blueprint gave no validator.');
    }

    expect($validator->validate())->toBeArray();
});

it('offers rich text without headings, images, tables or code', function (): void {
    $blueprint = new Blueprint;
    $blueprint->setHandle('newsletter');
    $blueprint->setContents(TemplateBlueprints::contents(campaignTemplate(), 1));

    $field = $blueprint->field(TemplateBlueprints::CONTENT_FIELD);

    expect($field instanceof Field ? $field->get('buttons') : null)->toBe(['bold', 'italic', 'anchor', 'unorderedlist', 'orderedlist', 'removeformat']);
});

it('keeps each link placeholder byte for byte when the inliner percent-escapes it', function (): void {
    // libxml 2.9 percent-escapes brackets and braces in an href when the inliner saves the
    // document; links already escaped that way stand in for it on a libxml that does not
    config(['aether-email-builder.unsubscribe_placeholder' => '{{unsubscribe_url}}']);
    $web = rawurlencode('[webversion]');
    $leave = rawurlencode('{{unsubscribe_url}}');
    $default = rawurlencode('[unsubscribe]');
    $blocks = [['type' => 'text', 'text' => "<p><a href=\"{$web}\">Web</a> <a href=\"{$leave}\">Leave</a> <a href=\"{$default}\">Default</a> <a href=\"https://example.com/?a%5B%5D=1\">Query</a> <a href=\"%5Bother%5D\">Other</a></p>"]];

    $html = app(CampaignCompiler::class)->compileBlocks(campaignTemplate(), $blocks, campaignBrand(), 'News')->html->html;

    expect($html)->toContain('<a href="[webversion]"')
        ->and(substr_count($html, 'href="{{unsubscribe_url}}"'))->toBe(2)
        ->and($html)->toContain('<a href="[unsubscribe]"')
        ->and($html)->toContain('href="https://example.com/?a%5B%5D=1"')
        ->and($html)->toContain('href="%5Bother%5D"')
        ->and($html)->not->toContain($web)
        ->and($html)->not->toContain($leave);
});
