<?php

declare(strict_types=1);

use Statamic\Entries\Entry as EntryObject;
use UAMSWeb\Aether\EmailBuilder\Compiler\CampaignCompiler;
use UAMSWeb\Aether\EmailBuilder\Compiler\EmailCompiler;
use UAMSWeb\Aether\EmailBuilder\Compiler\StampedCampaign;
use UAMSWeb\Aether\EmailBuilder\Http\Controllers\CampaignPreviewController;

/**
 * The preview page's toolbar: the width, color scheme and plain-text views, and the stamped downloads.
 *
 * @command  vendor/bin/pest tests/Integration/CampaignPreviewToolbarTest.php
 */

require_once __DIR__.'/preview-helpers.php';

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
