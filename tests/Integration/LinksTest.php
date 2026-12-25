<?php

declare(strict_types=1);

use Statamic\Entries\Entry as EntryObject;
use Statamic\Facades\Blink;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use UAMSWeb\Aether\EmailBuilder\Brand\BrandValues;
use UAMSWeb\Aether\EmailBuilder\Compiler\CampaignCompiler;
use UAMSWeb\Aether\EmailBuilder\Compiler\CampaignSource;
use UAMSWeb\Aether\EmailBuilder\Links\LinkPass;
use UAMSWeb\Aether\EmailBuilder\Links\LinkSettings;
use UAMSWeb\Aether\EmailBuilder\Preflight\CampaignPreflight;
use UAMSWeb\Aether\EmailBuilder\Preflight\Finding;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightResult;
use UAMSWeb\Aether\EmailBuilder\Templates\EmailTemplate;
use UAMSWeb\Aether\EmailBuilder\Templates\EmailTemplateRegistry;

/**
 * Link settings for a site at https://example.org with the campaign `spring-news`.
 */
function linksSettings(): LinkSettings
{
    return new LinkSettings('https://example.org/', ['utm_source' => 'newsletter', 'utm_medium' => 'email', 'utm_campaign' => 'spring-news']);
}

/**
 * The query the settings above add to a link.
 */
function linksQuery(): string
{
    return 'utm_source=newsletter&utm_medium=email&utm_campaign=spring-news';
}

/**
 * A campaign source on the newsletter template, with enough text that no other rule fires.
 *
 * @param  list<array<string, mixed>>  $blocks  The blocks after a heading and some text.
 * @param  LinkSettings|null  $settings  The link settings, or null for {@see linksSettings()}.
 */
function linksSource(array $blocks, ?LinkSettings $settings = null): CampaignSource
{
    $template = app(EmailTemplateRegistry::class)->find('newsletter');
    if (! $template instanceof EmailTemplate) {
        throw new RuntimeException('The newsletter template is not registered.');
    }

    return new CampaignSource(
        $template,
        [['type' => 'email_heading', 'text' => 'Clinic hours', 'level' => 'h2'], ['type' => 'email_text', 'text' => str_repeat('The clinic is open on weekdays. ', 10)], ...$blocks],
        new BrandValues(siteName: 'Example Health', postalAddress: ['100 Main Street', 'Springfield, AR 72000'], postalAddressSource: 'the brand config'),
        'Spring news',
        'Clinic hours and more',
        'en',
        $settings ?? linksSettings(),
    );
}

/**
 * The link findings of a campaign, as `rule severity: message`.
 *
 * @param  list<array<string, mixed>>  $blocks  The blocks after a heading and some text.
 * @param  EntryObject|null  $entry  The campaign entry, when one is checked.
 * @return list<string>
 */
function linksFindings(array $blocks, ?EntryObject $entry = null, ?LinkSettings $settings = null): array
{
    $result = app(CampaignPreflight::class)->checkSource(linksSource($blocks, $settings), $entry);

    return linksOf($result);
}

/**
 * The link, link text, unsubscribe and compile findings of a preflight result.
 *
 * @return list<string>
 */
function linksOf(PreflightResult $result): array
{
    $findings = array_filter($result->findings, fn (Finding $finding): bool => in_array($finding->rule, ['generic.links', 'generic.link_text', 'generic.unsubscribe', 'campaign.compiles'], true));

    return array_values(array_map(fn (Finding $finding): string => "{$finding->rule} {$finding->severity->value}: {$finding->message}", $findings));
}

/**
 * A rich-text block holding one link.
 *
 * @return array<string, mixed>
 */
function linksText(string $href, string $text = 'the clinic hours'): array
{
    return ['type' => 'text', 'text' => '<p>Read <a href="'.e($href).'">'.$text.'</a> today.</p>'];
}

it('resolves relative and entry links against the site, and tags every web link, in both parts', function (string $href, string $expected): void {
    $compiled = app(CampaignCompiler::class)->compileSource(linksSource([linksText($href)]));

    expect($compiled->html->html)->toContain('href="'.e($expected).'"')
        ->and($compiled->text)->toContain("the clinic hours ({$expected})");
})->with([
    'an entry path' => ['/news/clinic-hours', 'https://example.org/news/clinic-hours?'.linksQuery()],
    'a relative path' => ['news/clinic-hours', 'https://example.org/news/clinic-hours?'.linksQuery()],
    'a dot path' => ['./news', 'https://example.org/news?'.linksQuery()],
    'scheme-relative' => ['//cdn.example.net/guide', 'https://cdn.example.net/guide?'.linksQuery()],
    'an external link' => ['https://other.example.com/page', 'https://other.example.com/page?'.linksQuery()],
    'a query and fragment' => ['https://other.example.com/page?id=4#hours', 'https://other.example.com/page?id=4&'.linksQuery().'#hours'],
    'its own campaign value' => ['https://other.example.com/?utm_campaign=mine', 'https://other.example.com/?utm_campaign=mine&utm_source=newsletter&utm_medium=email'],
    'a mailto link' => ['mailto:clinic@example.org', 'mailto:clinic@example.org'],
    'an encoded query' => ['https://other.example.com/?a=1&b=2', 'https://other.example.com/?a=1&b=2&'.linksQuery()],
]);

it('resolves a path against a site that lives under a path', function (): void {
    $settings = new LinkSettings('https://example.org/fr/', []);

    expect(LinkPass::url('/fr/news', $settings))->toBe('https://example.org/fr/news')
        ->and(LinkPass::url('news', $settings))->toBe('https://example.org/fr/news');
});

it('tags a button unless the block turns tracking off', function (): void {
    $compiled = app(CampaignCompiler::class)->compileSource(linksSource([
        ['type' => 'email_button', 'label' => 'Register', 'url' => '/events/spring'],
        ['type' => 'email_button', 'label' => 'Partner site', 'url' => 'https://partner.example.com/', 'track' => false],
    ]));

    expect($compiled->html->html)->toContain('href="'.e('https://example.org/events/spring?'.linksQuery()).'"')
        ->toContain('href="https://partner.example.com/"')
        ->and($compiled->text)->toContain('Register: https://example.org/events/spring?'.linksQuery())
        ->toContain('Partner site: https://partner.example.com/');
});

it('leaves the sending service placeholders, anchors and empty links as they are', function (string $href): void {
    expect(LinkPass::url($href, linksSettings()))->toBe($href);
})->with(['[unsubscribe]', '[webversion]', '#top', '']);

it("reads a campaign entry's UTM values, falling back to the configured defaults and the slug", function (): void {
    config(['aether-email-builder.links' => ['utm_source' => 'clinic-news']]);
    $collection = Collection::make('campaigns');
    Blink::put('collection-campaigns', $collection);
    $entry = Entry::make();
    if (! $entry instanceof EntryObject) {
        throw new RuntimeException('Statamic made no entry.');
    }

    $entry->collection($collection);
    $entry->blueprint('newsletter');
    $entry->slug('spring-news');
    $entry->data(['title' => 'Spring', 'subject' => 'Spring news', 'utm_medium' => 'mail', 'email_builder' => []]);

    $links = app(CampaignCompiler::class)->read($entry)->links;

    expect($links->utm)->toBe(['utm_source' => 'clinic-news', 'utm_medium' => 'mail', 'utm_campaign' => 'spring-news'])
        ->and($links->base)->toStartWith('http');

    $entry->set('utm_campaign', 'spring-2027');
    expect(app(CampaignCompiler::class)->read($entry)->links->utm['utm_campaign'])->toBe('spring-2027');
});

it('refuses a links config not shaped as documented, and link settings that are not', function (Closure $make, string $message): void {
    expect($make)->toThrow(InvalidArgumentException::class, $message);
})->with([
    'not an array' => [fn (): array => LinkSettings::defaults('email'), 'The `aether-email-builder.links` config is not an array.'],
    'an unknown key' => [fn (): array => LinkSettings::defaults(['utm_term' => 'x']), "The `aether-email-builder.links` config has the unknown key 'utm_term'."],
    'a blank value' => [fn (): array => LinkSettings::defaults(['utm_source' => ' ']), 'The `aether-email-builder.links.utm_source` config is not text.'],
    'a relative base' => [fn (): LinkSettings => new LinkSettings('/site'), "The site address '/site' is not an absolute http or https address."],
    'an unknown parameter' => [fn (): LinkSettings => new LinkSettings(null, ['utm_term' => 'x']), "The link setting 'utm_term' is not a UTM parameter."],
    'a blank parameter' => [fn (): LinkSettings => new LinkSettings(null, ['utm_source' => '']), "The UTM parameter 'utm_source' is blank."],
]);

it('passes a campaign whose links are all absolute HTTPS links with descriptive text', function (): void {
    expect(linksFindings([linksText('/news/clinic-hours'), ['type' => 'email_button', 'label' => 'Register for the clinic', 'url' => 'https://example.org/register'], linksText('mailto:clinic@example.org', 'Email the clinic')]))->toBe([]);
});

it('blocks a link a reader cannot follow, naming the block', function (array $block, string $expected): void {
    /** @var array<string, mixed> $block */
    expect(linksFindings([$block]))->toBe([$expected]);
})->with([
    'an empty link' => [linksText(''), "generic.links blocker: Block 2's rich-text link 'the clinic hours' has no address. A link to an entry that was deleted has none."],
    'a script link' => [linksText('javascript:alert(1)'), "generic.links blocker: Block 2's rich-text link 'the clinic hours' is a script address. Link to a page instead."],
    'a malformed link' => [linksText('https://clinic hours.example.org/'), "generic.links blocker: Block 2's rich-text link 'the clinic hours' goes to 'https://clinic hours.example.org/', which is not an absolute https, mailto or tel address."],
    'another scheme' => [linksText('ftp://files.example.org/a'), "generic.links blocker: Block 2's rich-text link 'the clinic hours' goes to 'ftp://files.example.org/a', which is not an absolute https, mailto or tel address."],
    'a per-recipient tag' => [linksText('https://example.org/survey?email=[Email]'), "generic.links blocker: Block 2's rich-text link 'the clinic hours' carries a per-recipient value (https://example.org/survey?email=[Email]). Link to the same address for every reader."],
    'a merge placeholder' => [['type' => 'email_button', 'label' => 'Your survey', 'url' => 'https://example.org/s/%%merge:first_name%%'], "generic.links blocker: Block 2, the button 'Your survey', carries a per-recipient value (https://example.org/s/%%merge:first_name%%). Link to the same address for every reader."],
]);

it('blocks a relative link when the site address is unknown', function (): void {
    expect(linksFindings([linksText('/news')], settings: new LinkSettings))
        ->toBe(["generic.links blocker: Block 2's rich-text link 'the clinic hours' goes to '/news', which is not an absolute https, mailto or tel address."]);
});

it('warns on a link that is not HTTPS, and clears on the HTTPS address', function (): void {
    expect(linksFindings([linksText('http://example.org/hours')]))
        ->toBe(["generic.links warning: Block 2's rich-text link 'the clinic hours' goes to 'http://example.org/hours', which is not HTTPS. Use the https address."])
        ->and(linksFindings([linksText('https://example.org/hours')]))->toBe([]);
});

it('warns on link and button text that does not say where it goes, naming the rule', function (array $block, string $expected): void {
    /** @var array<string, mixed> $block */
    expect(linksFindings([$block]))->toBe([$expected]);
})->with([
    'click here' => [linksText('https://example.org/', 'Click here!'), "generic.link_text warning: Block 2's rich-text link 'Click here!' does not say where it goes. Use text that names the page or action, such as \"Read the clinic hours\"."],
    'read more' => [['type' => 'email_button', 'label' => 'Read more', 'url' => 'https://example.org/'], "generic.link_text warning: Block 2, the button 'Read more', does not say where it goes. Use text that names the page or action, such as \"Read the clinic hours\"."],
    'no text' => [['type' => 'text', 'text' => '<p><a href="https://example.org/"></a></p>'], "generic.link_text warning: Block 2's rich-text link has no text. Use text that names the page or action, such as \"Read the clinic hours\"."],
]);

it('blocks a rich-text link to an entry that is not published, naming the block, and clears once it is', function (): void {
    $pages = Collection::make('pages');
    Blink::put('collection-pages', $pages);
    $draft = Entry::make();
    if (! $draft instanceof EntryObject) {
        throw new RuntimeException('Statamic made no entry.');
    }

    $draft->id('aeb-draft');
    $draft->collection($pages);
    $draft->published(false);
    $draft->data(['title' => 'Clinic hours']);
    Entry::partialMock()->shouldReceive('find')->with('aeb-draft')->andReturn($draft);

    $collection = Collection::make('campaigns');
    Blink::put('collection-campaigns', $collection);
    $campaign = Entry::make();
    if (! $campaign instanceof EntryObject) {
        throw new RuntimeException('Statamic made no entry.');
    }

    $link = ['type' => 'text', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'statamic://entry::aeb-draft']]], 'text' => 'the clinic hours'];
    $campaign->collection($collection);
    $campaign->blueprint('newsletter');
    $campaign->data(['email_builder' => [
        ['type' => 'set', 'attrs' => ['values' => ['type' => 'email_heading', 'text' => 'Clinic hours']]],
        ['type' => 'set', 'attrs' => ['enabled' => false, 'values' => ['type' => 'email_spacer']]],
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Plain words.']]],
        ['type' => 'set', 'attrs' => ['values' => ['type' => 'email_divider']]],
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Read '], $link]],
    ]]);

    $result = app(CampaignPreflight::class)->checkSource(linksSource([linksText('/pages/clinic-hours')]), $campaign);
    expect(linksOf($result))->toBe(["generic.links blocker: Block 3's rich text links to the entry 'Clinic hours', which is draft. Publish it, or link elsewhere."]);

    $draft->published(true);
    expect(linksOf(app(CampaignPreflight::class)->checkSource(linksSource([linksText('/pages/clinic-hours')]), $campaign)))->toBe([]);
});

it('blocks a message with more than one unsubscribe link, and passes one with exactly one', function (): void {
    expect(linksFindings([linksText('[unsubscribe]', 'Stop these emails')]))->toBe([
        "generic.unsubscribe blocker: The compiled HTML part has 2 unsubscribe links to [unsubscribe]; it needs exactly one, the footer's. Remove the placeholder from the content.",
        "generic.unsubscribe blocker: The compiled text part has 2 unsubscribe links to [unsubscribe]; it needs exactly one, the footer's. Remove the placeholder from the content.",
    ])->and(linksFindings([]))->toBe([]);

    $compiled = app(CampaignCompiler::class)->compileSource(linksSource([]));
    expect(substr_count($compiled->html->html, 'href="[unsubscribe]"'))->toBe(1);
});

it('leaves an address that lost its scheme unresolved, and blocks it', function (string $href): void {
    expect(LinkPass::url($href, linksSettings()))->toBe($href)
        ->and(linksFindings([linksText($href)]))->toBe(["generic.links blocker: Block 2's rich-text link 'the clinic hours' goes to '{$href}', which is not an absolute https, mailto or tel address."]);
})->with(['www.example.org/clinics', 'example.org', 'clinic@example.org']);

it('passes ordinary addresses the stricter checks must not catch', function (string $href): void {
    expect(linksFindings([linksText($href)]))->toBe([]);
})->with([
    'a bracketed query key' => 'https://example.org/events?filter[type]=clinic',
    'an IPv6 host' => 'https://[2001:db8::1]/clinic',
    'a non-ASCII path' => 'https://example.org/español/clinic',
    'a mailto with a subject' => 'mailto:clinic@example.org?subject=Clinic hours',
    'a tel link' => 'tel:+15015551234',
]);

it('compiles a tel button', function (): void {
    expect(linksFindings([['type' => 'email_button', 'label' => 'Call the clinic', 'url' => 'tel:+15015551234']]))->toBe([]);
});

it("leaves a host's own unsubscribe placeholder as written, and counts it", function (): void {
    $settings = new LinkSettings('https://example.org/', ['utm_source' => 'newsletter'], ['*|UNSUBSCRIBE|*']);

    expect(LinkPass::url('*|UNSUBSCRIBE|*', $settings))->toBe('*|UNSUBSCRIBE|*');
});

it('checks the content a localized campaign inherits from its origin', function (): void {
    $pages = Collection::make('pages');
    Blink::put('collection-pages', $pages);
    $draft = Entry::make();
    if (! $draft instanceof EntryObject) {
        throw new RuntimeException('Statamic made no entry.');
    }

    $draft->id('aeb-draft-2');
    $draft->collection($pages);
    $draft->published(false);
    $draft->data(['title' => 'Clinic hours']);

    $collection = Collection::make('campaigns');
    Blink::put('collection-campaigns', $collection);
    $origin = Entry::make();
    $localization = Entry::make();
    if (! $origin instanceof EntryObject || ! $localization instanceof EntryObject) {
        throw new RuntimeException('Statamic made no entry.');
    }

    $origin->id('aeb-origin');
    $origin->collection($collection);
    $origin->blueprint('newsletter');
    $origin->data(['email_builder' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'statamic://entry::aeb-draft-2']]], 'text' => 'the clinic hours']]]]]);

    $localization->collection($collection);
    $localization->blueprint('newsletter');
    $localization->id('aeb-localization');
    $localization->origin($origin);
    Blink::put('origin-Entry-aeb-localization', $origin);
    $mock = Entry::partialMock();
    $mock->shouldReceive('find')->with('aeb-draft-2')->andReturn($draft);
    $mock->shouldReceive('find')->with('aeb-origin')->andReturn($origin);

    expect(linksOf(app(CampaignPreflight::class)->checkSource(linksSource([linksText('/pages/clinic-hours')]), $localization)))
        ->toBe(["generic.links blocker: Block 0's rich text links to the entry 'Clinic hours', which is draft. Publish it, or link elsewhere."]);
});

it('tags a link whose text holds a merge tag, and compiles the tag to its placeholder in both parts', function (): void {
    $campaign = app(CampaignCompiler::class)->compileSource(linksSource([
        ['type' => 'text', 'text' => '<p><a href="/hours">Your hours, {{ first_name }}</a></p>'],
    ]));

    expect($campaign->html->html)->toContain('<a href="https://example.org/hours?'.e(linksQuery()).'" ')
        ->and($campaign->html->html)->toContain('>Your hours, %%merge:first_name%%</a>')
        ->and($campaign->text)->toContain('Your hours, %%merge:first_name%% (https://example.org/hours?'.linksQuery().')')
        ->and($campaign->html->html.$campaign->text)->not->toContain('{{');
});
