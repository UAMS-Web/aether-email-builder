<?php

declare(strict_types=1);

use Statamic\Auth\File\User as UserObject;
use Statamic\Auth\PermissionCache;
use Statamic\Entries\Entry as EntryObject;
use Statamic\Facades\Blink;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\User;
use UAMSWeb\Aether\EmailBuilder\Actions\PreviewCampaign;
use UAMSWeb\Aether\EmailBuilder\Compiler\CampaignCompiler;
use UAMSWeb\Aether\EmailBuilder\Compiler\EmailCompiler;
use UAMSWeb\Aether\EmailBuilder\Compiler\StampedCampaign;
use UAMSWeb\Aether\EmailBuilder\Http\Controllers\CampaignPreviewController;
use UAMSWeb\Aether\EmailBuilder\Preflight\Finding;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightCampaign;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRule;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRules;

/**
 * A campaign's preview page in the Control Panel shows its preflight result, its framed email and its text part, to a user who may view it.
 *
 * @command  vendor/bin/pest tests/Integration/CampaignPreviewTest.php
 */

/**
 * A campaign entry built in memory and never saved, which the entry repository finds by its id.
 *
 * @param  array<string, mixed>  $data  The entry's data.
 * @param  string  $collection  The collection's handle.
 */
function previewEntry(array $data, string $collection = 'campaigns'): EntryObject
{
    $made = Collection::make($collection);
    Blink::put("collection-{$collection}", $made);

    $entry = Entry::make();
    if (! $entry instanceof EntryObject) {
        throw new RuntimeException('Statamic made no entry.');
    }

    $entry->id('aeb-'.bin2hex(random_bytes(6)));
    $entry->collection($made);
    if ($collection === 'campaigns') {
        $entry->blueprint('newsletter');
    }

    $entry->data($data);
    Entry::partialMock()->shouldReceive('find')->with($entry->id())->andReturn($entry);

    return $entry;
}

/**
 * A campaign with a paragraph and a subject.
 *
 * @return array<string, mixed>
 */
function previewData(): array
{
    return ['title' => 'Spring', 'subject' => 'Spring news', 'preheader' => 'Clinic hours', 'email_builder' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Saved paragraph']]]]];
}

/**
 * A user built in memory and never saved.
 *
 * @param  string  $id  The user's id.
 * @param  bool  $super  Whether the user is a super user, who may view every campaign.
 */
function previewUser(string $id, bool $super = false): UserObject
{
    $user = User::make();
    if (! $user instanceof UserObject) {
        throw new RuntimeException('Statamic made no user.');
    }

    $user->id($id);
    $user->email("{$id}@example.test");
    if ($super) {
        $user->makeSuper();
    }

    return $user;
}

/**
 * A user who is not a super user and holds only the given permissions.
 *
 * @param  string  $id  The user's id.
 * @param  list<string>  $permissions  The permissions, as a role would grant them.
 */
function previewUserWith(string $id, array $permissions): UserObject
{
    $user = previewUser($id);
    app(PermissionCache::class)->put($id, collect($permissions));

    return $user;
}

/**
 * Sign in a super user, who may view every campaign.
 */
function previewAsSuper(): void
{
    test()->actingAs(previewUser('aeb-super', true));
}

/**
 * The preview page's address for an entry.
 *
 * @param  EntryObject  $entry  The campaign entry.
 * @param  string  $suffix  The path after the page's own.
 */
function previewUrl(EntryObject $entry, string $suffix = ''): string
{
    $id = $entry->id();
    if (! is_string($id)) {
        throw new RuntimeException('The entry has no id.');
    }

    return previewRoute($id).$suffix;
}

/**
 * The preview page's address for an id.
 *
 * @param  string  $id  The entry id.
 */
function previewRoute(string $id): string
{
    $url = cp_route('aether-email-builder.preview', ['id' => $id]);
    if (! is_string($url)) {
        throw new RuntimeException('There is no preview route.');
    }

    return $url;
}

it('shows the preflight result, the framed email and the text part of a campaign', function (): void {
    previewAsSuper();
    config(['aether-email-builder.brand.default.postal_address' => "4301 West Markham Street\nLittle Rock, AR 72205"]);
    $entry = previewEntry([...previewData(), 'subject' => 'RE: Spring news']);

    $page = $this->get(previewUrl($entry))->assertOk()->getContent();

    expect($page)->toContain('This campaign cannot be sent until the blocker below is fixed.')
        ->and($page)->toContain('The subject starts with &#039;RE:&#039;')
        ->and($page)->toContain('<code>generic.subject</code>')
        ->and($page)->toContain('<strong>Subject:</strong> RE: Spring news')
        ->and($page)->toContain('src="'.e(previewUrl($entry, '/email')).'"')
        ->and($page)->toContain('sandbox=""')
        ->and($page)->not->toContain('<pre class="text"');
});

it('keeps every campaign value inside v-pre, where the Control Panel reads no Vue expression', function (): void {
    previewAsSuper();
    $page = (string) $this->get(previewUrl(previewEntry([...previewData(), 'subject' => '{{ 7 * 191 }}'])))->getContent();

    $start = strpos($page, '<div v-pre class="aeb-preview"');
    $value = strpos($page, '{{ 7 * 191 }}');

    if ($start === false || $value === false) {
        throw new RuntimeException('The page has no preview block or no subject.');
    }

    expect($value)->toBeGreaterThan($start);
});

it('escapes every part of a finding', function (): void {
    previewAsSuper();
    app(PreflightRules::class)->add(new class implements PreflightRule
    {
        public function check(PreflightCampaign $campaign): array
        {
            return [Finding::warning('<i>rule</i>', '<i>message</i>', '<i>authority</i>')];
        }
    });

    $page = (string) $this->get(previewUrl(previewEntry(previewData())))->getContent();

    expect($page)->toContain('<code>&lt;i&gt;rule&lt;/i&gt;</code>: &lt;i&gt;authority&lt;/i&gt;')
        ->and($page)->toContain('&lt;i&gt;message&lt;/i&gt;</p>')
        ->and($page)->not->toContain('<i>');
});

it('says a campaign that passes may be sent, and lists its warnings', function (): void {
    previewAsSuper();
    config(['aether-email-builder.brand.default.postal_address' => "4301 West Markham Street\nLittle Rock, AR 72205"]);

    $page = (string) $this->get(previewUrl(previewEntry([...previewData(), 'preheader' => ''])))->getContent();

    expect($page)->toContain('Nothing blocks this campaign from being sent. Read the warnings below before sending.')
        ->and($page)->toContain('<code>generic.preheader</code>');
});

it('serves the compiled email alone, with no scripts and no caching', function (): void {
    previewAsSuper();
    $email = $this->get(previewUrl(previewEntry(previewData()), '/email'));

    $email->assertOk()
        ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'no-referrer');
    expect($email->headers->get('Content-Security-Policy'))->toContain("default-src 'none'")
        ->and($email->getContent())->toContain('<title>Spring news</title>')
        ->and($email->getContent())->toContain('Saved paragraph');
});

it('shows only the preflight result of a campaign that does not compile', function (): void {
    previewAsSuper();
    $entry = previewEntry([...previewData(), 'email_builder' => [['type' => 'email_image', 'image' => 'https://example.test/a.png', 'alt' => '']]]);

    $page = (string) $this->get(previewUrl($entry))->assertOk()->getContent();

    expect($page)->toContain('<code>campaign.compiles</code>')
        ->and($page)->not->toContain('<iframe');
    $this->get(previewUrl($entry, '/email'))->assertNotFound();
});

it('finds no campaign of an unknown id or in another collection', function (string $suffix): void {
    previewAsSuper();
    Entry::partialMock()->shouldReceive('find')->with('aeb-unknown')->andReturn(null);

    $this->get(previewRoute('aeb-unknown').$suffix)->assertNotFound();
    $this->get(previewUrl(previewEntry(previewData(), 'pages'), $suffix))->assertNotFound();
})->with(['the page' => [''], 'the email' => ['/email']]);

it('refuses a Control Panel user who may not view the campaign', function (string $suffix): void {
    $this->actingAs(previewUserWith('aeb-viewer', ['access cp', 'view pages entries']));

    $this->get(previewUrl(previewEntry(previewData()), $suffix))->assertForbidden();
})->with(['the page' => [''], 'the email' => ['/email']]);

it('shows the campaign to an editor who may view the collection, without being a super user', function (string $suffix): void {
    $this->actingAs(previewUserWith('aeb-editor', ['access cp', 'view campaigns entries']));

    $this->get(previewUrl(previewEntry(previewData()), $suffix))->assertOk();
})->with(['the page' => [''], 'the email' => ['/email']]);

it('offers the preview action on one campaign, to a user who may view it, and opens its page', function (): void {
    $action = new PreviewCampaign;
    $entry = previewEntry(previewData());
    $super = previewUser('aeb-super', true);

    expect($action->visibleTo($entry))->toBeTrue()
        ->and($action->visibleTo(previewEntry(previewData(), 'pages')))->toBeFalse()
        ->and($action->visibleTo('not an entry'))->toBeFalse()
        ->and($action->visibleToBulk(collect([$entry])))->toBeFalse()
        ->and($action->authorize($super, $entry))->toBeTrue()
        ->and($action->authorize(previewUserWith('aeb-editor', ['access cp', 'view campaigns entries']), $entry))->toBeTrue()
        ->and($action->authorize(previewUserWith('aeb-viewer', ['access cp', 'view pages entries']), $entry))->toBeFalse()
        ->and($action->triggersFullPageRefresh())->toBeTrue()
        ->and($action->redirect(collect([$entry]), []))->toBe(previewUrl($entry))
        ->and($action->toArray()['confirm'])->toBeFalse();
});

/**
 * The preview page's HTML for an entry, with the given choices in its query.
 *
 * @param  EntryObject  $entry  The campaign entry.
 * @param  array<string, string>  $query  The page's choices.
 */
function previewPage(EntryObject $entry, array $query = []): string
{
    return (string) test()->get(previewUrl($entry).($query === [] ? '' : '?'.http_build_query($query)))->assertOk()->getContent();
}

/**
 * The preview frame's opening tag on a page, failing when there is none.
 *
 * @param  string  $page  The page's HTML.
 */
function previewFrame(string $page): string
{
    if (preg_match('/<iframe\b[^>]*>/', $page, $match) !== 1) {
        throw new RuntimeException('The page has no frame.');
    }

    return $match[0];
}

/**
 * The links in a toolbar group, with their text and whether each is current.
 *
 * @param  string  $page  The page's HTML.
 * @param  string  $name  The group's name: view, width or scheme.
 * @return array<string, array{href: string, current: bool}>
 */
function previewChoices(string $page, string $name): array
{
    if (preg_match('/<div role="group" aria-labelledby="aeb-preview-'.$name.'".*?<\/div>/s', $page, $group) !== 1) {
        throw new RuntimeException("The page has no {$name} group.");
    }

    preg_match_all('/<a href="([^"]+)" class="aeb-preview-choice" aria-current="(true|false)"[^>]*>([^<]+)<\/a>/', $group[0], $links, PREG_SET_ORDER);
    $choices = [];
    foreach ($links as [, $href, $current, $text]) {
        $choices[$text] = ['href' => html_entity_decode($href), 'current' => $current === 'true'];
    }

    return $choices;
}

it('offers desktop and mobile widths, and frames the email at the one chosen', function (): void {
    previewAsSuper();
    $entry = previewEntry(previewData());

    $desktop = previewPage($entry);
    $mobile = previewPage($entry, ['width' => 'mobile', 'scheme' => 'dark']);

    expect(previewFrame($desktop))->toContain('width: 100%;')->toContain('title="Email, desktop width, light mode"')
        ->and(previewFrame($mobile))->toContain('width: 375px;')->toContain('title="Email, mobile width, dark mode"')
        ->and(array_map(fn (array $link): bool => $link['current'], previewChoices($desktop, 'width')))->toBe(['Desktop' => true, 'Mobile' => false])
        ->and(array_map(fn (array $link): bool => $link['current'], previewChoices($mobile, 'width')))->toBe(['Desktop' => false, 'Mobile' => true])
        ->and(previewChoices($mobile, 'width')['Desktop']['href'])->toBe(previewUrl($entry).'?width=desktop&scheme=dark&view=email');
});

it('serves the email with its dark palette always on in dark mode, and always off in light mode', function (): void {
    previewAsSuper();
    $entry = previewEntry(previewData());
    $compiled = app(CampaignCompiler::class)->compile($entry)->html->html;

    $light = (string) $this->get(previewUrl($entry, '/email'))->getContent();
    $dark = (string) $this->get(previewUrl($entry, '/email?scheme=dark'))->getContent();
    $page = previewPage($entry, ['scheme' => 'dark']);

    expect($compiled)->toContain(EmailCompiler::DARK_MEDIA_QUERY.' { .aeb-background')
        ->and($light)->not->toContain(EmailCompiler::DARK_MEDIA_QUERY)
        ->and($dark)->not->toContain(EmailCompiler::DARK_MEDIA_QUERY)
        ->and($dark)->toContain('@media all { .aeb-background { background-color: #09090b !important; }')
        ->and(str_replace('@media all { .aeb-background', EmailCompiler::DARK_MEDIA_QUERY.' { .aeb-background', $dark))->toBe($compiled)
        ->and(str_replace('@media not all { .aeb-background', EmailCompiler::DARK_MEDIA_QUERY.' { .aeb-background', $light))->toBe($compiled)
        ->and(previewFrame($page))->toContain('src="'.e(previewUrl($entry, '/email?scheme=dark')).'"')
        ->and(array_map(fn (array $link): bool => $link['current'], previewChoices($page, 'scheme')))->toBe(['Light' => false, 'Dark' => true]);
});

it('shows the plain-text part of the same blocks in place of the frame', function (): void {
    previewAsSuper();
    $entry = previewEntry(previewData());

    $page = previewPage($entry, ['view' => 'text']);
    $text = app(CampaignCompiler::class)->compile($entry)->text;

    expect($page)->not->toContain('<iframe')
        ->and($page)->toMatch('/<pre class="text"[^>]*>[^<]*Saved paragraph/')
        ->and($page)->toContain('>'.e($text).'</pre>')
        ->and(array_map(fn (array $link): bool => $link['current'], previewChoices($page, 'view')))->toBe(['Email' => false, 'Plain text' => true]);
});

it('falls back to the default for a choice it does not know', function (): void {
    previewAsSuper();
    $entry = previewEntry(previewData());

    $page = previewPage($entry, ['width' => 'tablet', 'scheme' => 'sepia', 'view' => 'source']);
    $email = (string) $this->get(previewUrl($entry, '/email?scheme=sepia'))->getContent();

    expect(previewFrame($page))->toBe(previewFrame(previewPage($entry)))
        ->and($email)->toContain('@media not all { .aeb-background');
});

it('frames the email in a sandbox that allows no script, form, popup or navigation', function (): void {
    previewAsSuper();
    $frame = previewFrame(previewPage(previewEntry(previewData()), ['scheme' => 'dark', 'width' => 'mobile']));

    expect($frame)->toContain(' sandbox="" ')
        ->and($frame)->not->toContain('allow-')
        ->and($frame)->not->toContain(' allow=');
});

it('downloads the compiled HTML and text as files named from the campaign slug, stamped as a preview', function (string $format, string $type): void {
    previewAsSuper();
    $entry = previewEntry(previewData());
    $entry->slug('Spring News 2027');

    $compiled = app(CampaignCompiler::class)->compile($entry);
    $extension = CampaignPreviewController::DOWNLOADS[$format][0];

    $response = $this->get(previewUrl($entry, "/download/{$format}"))->assertOk()
        ->assertHeader('Content-Type', $type)
        ->assertHeader('Content-Disposition', "attachment; filename=spring-news-2027.{$extension}")
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    $body = (string) $response->getContent();
    $sample = StampedCampaign::SAMPLE_UNSUBSCRIBE;
    $expected = $format === 'html'
        ? str_replace("\n".CampaignPreviewController::DOWNLOAD_BANNER, '', $body)
        : substr($body, strlen(CampaignPreviewController::DOWNLOAD_TEXT_NOTICE."\n\n"));

    expect($body)->not->toContain('[unsubscribe]')->toContain($sample)
        ->and($format === 'html' ? substr_count($body, CampaignPreviewController::DOWNLOAD_BANNER) : (int) str_starts_with($body, CampaignPreviewController::DOWNLOAD_TEXT_NOTICE."\n\n"))->toBe(1)
        ->and($expected)->toBe(str_replace('[unsubscribe]', $sample, $format === 'html' ? $compiled->html->html : $compiled->text))
        ->and(previewPage($entry))->toContain('href="'.e(previewUrl($entry, "/download/{$format}")).'" download');
})->with([
    'html' => ['html', 'text/html; charset=UTF-8'],
    'text' => ['text', 'text/plain; charset=UTF-8'],
]);

it('names a download after the campaign when it has no slug', function (): void {
    previewAsSuper();

    $this->get(previewUrl(previewEntry(previewData()), '/download/text'))
        ->assertHeader('Content-Disposition', 'attachment; filename=campaign.txt');
});

it('refuses a download of an unknown format, of a campaign that does not compile, or to a user who may not view it', function (): void {
    $entry = previewEntry(previewData());
    $broken = previewEntry([...previewData(), 'email_builder' => [['type' => 'email_image', 'image' => 'https://example.test/a.png', 'alt' => '']]]);

    test()->actingAs(previewUserWith('aeb-nobody', ['access cp']));
    $this->get(previewUrl($entry, '/download/html'))->assertForbidden();

    previewAsSuper();
    $this->get(previewUrl($entry, '/download/pdf'))->assertNotFound();
    $this->get(previewUrl($broken, '/download/html'))->assertNotFound();
});

it('names every toolbar control and group, and marks one choice current in each group', function (): void {
    previewAsSuper();
    $page = previewPage(previewEntry(previewData()));

    expect($page)->toContain('<nav class="aeb-preview-toolbar" aria-label="Preview options"')
        ->and($page)->toContain('<span id="aeb-preview-view"')
        ->and($page)->toContain('<span id="aeb-preview-width"')
        ->and($page)->toContain('<span id="aeb-preview-scheme"')
        ->and($page)->toContain('<span id="aeb-preview-download"')
        ->and(array_keys(previewChoices($page, 'view')))->toBe(['Email', 'Plain text'])
        ->and(array_keys(previewChoices($page, 'width')))->toBe(['Desktop', 'Mobile'])
        ->and(array_keys(previewChoices($page, 'scheme')))->toBe(['Light', 'Dark']);

    foreach (['view', 'width', 'scheme'] as $name) {
        expect(array_filter(previewChoices($page, $name), fn (array $link): bool => $link['current']))->toHaveCount(1);
    }

    // No two links in the toolbar share a name, so a list of the page's links tells them apart
    preg_match('/<nav class="aeb-preview-toolbar".*?<\/nav>/s', $page, $toolbar);
    preg_match_all('/<a [^>]*>([^<]+)<\/a>/', $toolbar[0] ?? '', $names);
    expect($names[1])->toHaveCount(8)->and(array_unique($names[1]))->toHaveCount(8)
        ->and($names[1])->toContain('HTML file', 'Text file');
});

it("switches only the head's dark-mode rule, leaving an editor's text that quotes it as written", function (string $scheme): void {
    previewAsSuper();
    $quote = 'Use '.EmailCompiler::DARK_MEDIA_QUERY.' for dark mode.';
    $entry = previewEntry([...previewData(), 'email_builder' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $quote]]]]]);

    $email = (string) $this->get(previewUrl($entry, '/email?scheme='.$scheme))->getContent();
    $head = strstr($email, '</head>', true);

    expect(strstr($email, '</head>'))->toContain(e($quote))
        ->and($head)->not->toContain(EmailCompiler::DARK_MEDIA_QUERY)
        ->and($head)->toContain(($scheme === 'dark' ? '@media all' : '@media not all').' { .aeb-background');
})->with(['light', 'dark']);

it('names the plain-text part as a focusable region, and marks the current choice by more than color', function (): void {
    previewAsSuper();
    $entry = previewEntry(previewData());

    $text = previewPage($entry, ['view' => 'text']);
    $email = previewPage($entry, ['width' => 'mobile']);

    expect($text)->toMatch('/<pre class="text" role="region" aria-label="Plain text" tabindex="0"/')
        ->and($email)->toMatch('/aria-current="true" style="[^"]*font-weight: 700; text-decoration: underline;/')
        ->and($email)->toMatch('/aria-current="false" style="[^"]*text-decoration: none;/')
        ->and(previewFrame($email))->toContain('width: 375px; height: 48rem;')->not->toContain('max-width');
});
