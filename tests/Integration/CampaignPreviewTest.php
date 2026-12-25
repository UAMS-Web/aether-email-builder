<?php

declare(strict_types=1);

use Statamic\Facades\Entry;
use Statamic\Facades\User;
use UAMSWeb\Aether\EmailBuilder\Actions\PreviewCampaign;
use UAMSWeb\Aether\EmailBuilder\Preflight\Finding;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightCampaign;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRule;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRules;

/**
 * A campaign's preview page in the Control Panel shows its preflight result, its framed email and its text part, to a user who may view it.
 *
 * @command  vendor/bin/pest tests/Integration/CampaignPreviewTest.php
 */

require_once __DIR__.'/preview-helpers.php';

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

it('shows each merge tag with its sample value in the framed email and the subject, never the placeholder', function (): void {
    previewAsSuper();
    $entry = previewEntry([...previewData(), 'subject' => 'For {{ first_name }}', 'email_builder' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Hello {{ first_name }} from {{ site_name }}']]]]]);

    $email = (string) $this->get(previewUrl($entry, '/email'))->assertOk()->getContent();
    $page = (string) $this->get(previewUrl($entry))->assertOk()->getContent();

    expect($email)->toContain('Hello Alex from UAMS Health')->toContain('<title>For Alex</title>')->not->toContain('%%merge:')
        ->and($page)->toContain('<strong>Subject:</strong> For Alex')->not->toContain('%%merge:');
});
