<?php

declare(strict_types=1);

use Statamic\Contracts\Tokens\Token as TokenContract;
use Statamic\CP\LivePreview;
use Statamic\Entries\Entry as EntryObject;
use Statamic\Facades\Blink;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Token;
use Statamic\Tokens\Handlers\LivePreview as LivePreviewHandler;
use UAMSWeb\Aether\EmailBuilder\Preflight\Finding;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightCampaign;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRule;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRules;
use UAMSWeb\Aether\EmailBuilder\ServiceProvider;

/**
 * A campaign's live preview targets show its email, its text part and its preflight result, and only to a live preview token of a campaign.
 *
 * @command  vendor/bin/pest tests/Integration/CampaignPreviewTest.php
 */

/**
 * A campaign entry built in memory and never saved, in the given collection.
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

    $entry->collection($made);
    if ($collection === 'campaigns') {
        $entry->blueprint('newsletter');
    }

    $entry->data($data);

    return $entry;
}

/**
 * A live preview token holding an entry, as the Control Panel makes one, with a name no other test worker uses.
 *
 * @param  EntryObject  $entry  The entry, with any unsaved values as supplements.
 */
function previewToken(EntryObject $entry): TokenContract
{
    return previewMade(app(LivePreview::class)->tokenize('aeb-'.bin2hex(random_bytes(8)), $entry));
}

/**
 * Note a token a test made, so it can be deleted; with none, hand back and forget every one noted.
 *
 * @param  TokenContract|null  $token  The token to note.
 * @return ($token is null ? list<TokenContract> : TokenContract)
 */
function previewMade(?TokenContract $token = null): TokenContract|array
{
    static $made = [];
    if ($token instanceof TokenContract) {
        $made[] = $token;

        return $token;
    }

    [$all, $made] = [$made, []];

    return $all;
}

/**
 * A campaign with a paragraph, a postal address-less site, and a subject.
 *
 * @return array<string, mixed>
 */
function previewData(): array
{
    return ['title' => 'Spring', 'subject' => 'Spring news', 'preheader' => 'Clinic hours', 'email_builder' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Saved paragraph']]]]];
}

/**
 * The query a dataset's closure builds.
 *
 * @param  Closure  $query  A closure returning the query string.
 */
function previewQuery(Closure $query): string
{
    $built = $query();
    if (! is_string($built)) {
        throw new RuntimeException('The query is not a string.');
    }

    return $built;
}

afterEach(function (): void {
    // Remove the tokens a test made, which are files the workers share a directory for
    foreach (previewMade() as $token) {
        $token->delete();
    }
});

it('offers the email, its text part and its preflight result as preview targets of a campaign', function (): void {
    $targets = previewEntry(previewData())->previewTargets();
    if (! $targets instanceof Illuminate\Support\Collection) {
        throw new RuntimeException('The entry has no preview targets.');
    }

    $targets = $targets->pluck('url', 'label')->all();

    expect($targets)->toMatchArray([
        'Email' => '/!/aether-email-builder/preview/email',
        'Plain text' => '/!/aether-email-builder/preview/text',
        'Preflight' => '/!/aether-email-builder/preview/preflight',
    ]);
});

it('shows the email and its text part as the editor holds them, unsaved values included', function (): void {
    $entry = previewEntry(previewData());
    $entry->setSupplement('subject', 'Unsaved subject');
    $entry->setSupplement('email_builder', [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Unsaved paragraph']]]]);

    $token = previewToken($entry)->token();

    $email = $this->get("/!/aether-email-builder/preview/email?token={$token}");
    $text = $this->get("/!/aether-email-builder/preview/text?token={$token}");

    $email->assertOk()->assertHeader('Content-Type', 'text/html; charset=UTF-8')->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Referrer-Policy', 'no-referrer');
    expect($email->headers->get('Content-Security-Policy'))->toContain("default-src 'none'")
        ->and($email->getContent())->toContain('<title>Unsaved subject</title>')
        ->and($email->getContent())->toContain('Unsaved paragraph')
        ->and($email->getContent())->not->toContain('Saved paragraph');
    $text->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8');
    expect($text->getContent())->toContain('Unsaved paragraph')
        ->and($text->getContent())->toContain('Unsubscribe: [unsubscribe]');
});

it('shows the preflight result with each finding, its rule and its authority, escaped', function (): void {
    $entry = previewEntry(['subject' => 'RE: <b>news</b>'] + previewData());
    $token = previewToken($entry)->token();

    $page = $this->get("/!/aether-email-builder/preview/preflight?token={$token}");

    $page->assertOk()->assertHeader('Content-Type', 'text/html; charset=UTF-8');
    expect($page->getContent())->toContain('cannot be sent until the 2 blockers below are fixed')
        ->and($page->getContent())->toContain('The sending site has no postal address for the footer.')
        ->and($page->getContent())->toContain('<code>generic.postal_address</code>: CAN-SPAM Act, 15 U.S.C. 7704(a)(5)(A)(iii)')
        ->and($page->getContent())->toContain('The subject starts with &#039;RE:&#039;');
});

it('escapes every part of a finding on the preflight page', function (): void {
    app(PreflightRules::class)->add(new class implements PreflightRule
    {
        public function check(PreflightCampaign $campaign): array
        {
            return [Finding::warning('<i>rule</i>', '<i>message</i>', '<i>authority</i>')];
        }
    });
    $token = previewToken(previewEntry(previewData()))->token();

    $page = (string) $this->get("/!/aether-email-builder/preview/preflight?token={$token}")->getContent();

    expect($page)->toContain('<code>&lt;i&gt;rule&lt;/i&gt;</code>: &lt;i&gt;authority&lt;/i&gt;')
        ->and($page)->toContain('<p class="message">&lt;i&gt;message&lt;/i&gt;</p>')
        ->and($page)->not->toContain('<i>');
});

it('shows a campaign that passes, with its warnings', function (): void {
    config(['aether-email-builder.brand.default.postal_address' => "1 Main Street\nSpringfield"]);
    $token = previewToken(previewEntry(['preheader' => ''] + previewData()))->token();

    $page = $this->get("/!/aether-email-builder/preview/preflight?token={$token}")->getContent();

    expect($page)->toContain('Nothing blocks this campaign from being sent. Read the warnings below before sending.')
        ->and($page)->toContain('<code>generic.preheader</code>');
});

it('shows the preflight result in place of a campaign that does not compile', function (string $part): void {
    $entry = previewEntry(previewData());
    $entry->setSupplement('email_builder', [['type' => 'set', 'attrs' => ['id' => 'b', 'values' => ['type' => 'email_button', 'label' => 'Go', 'url' => 'javascript:alert(1)']]]]);

    $token = previewToken($entry)->token();

    $page = $this->get("/!/aether-email-builder/preview/{$part}?token={$token}");

    $page->assertOk()->assertHeader('Content-Type', 'text/html; charset=UTF-8');
    expect($page->getContent())->toContain('<code>campaign.compiles</code>');
})->with(['email', 'text']);

it('shows nothing without a live preview token of a campaign', function (Closure $query): void {
    $this->get('/!/aether-email-builder/preview/email'.previewQuery($query))->assertNotFound();
})->with([
    'no token' => [fn (): string => ''],
    'an unknown token' => [fn (): string => '?token=aeb-unknown'],
    'a token of another kind holding a campaign' => [function (): string {
        // Another handler's token whose name a live preview also cached a campaign under
        $live = previewToken(previewEntry(previewData()));
        $live->delete();

        $token = previewMade(Token::make($live->token(), 'App\\Handlers\\Other'));
        $token->save();

        return '?token='.$token->token();
    }],
    'a live preview of an entry in another collection' => [fn (): string => '?token='.previewToken(previewEntry(['title' => 'About'], 'pages'))->token()],
]);

it('leaves out an empty action route prefix rather than writing a protocol-relative address', function (): void {
    config(['statamic.routes.action' => '']);
    new ServiceProvider(app())->bootAddon();
    $targets = previewEntry(previewData())->previewTargets();
    if (! $targets instanceof Illuminate\Support\Collection) {
        throw new RuntimeException('The entry has no preview targets.');
    }

    expect($targets->pluck('url', 'label')->get('Email'))->toBe('/aether-email-builder/preview/email');
});

it('serves only the three parts', function (): void {
    $token = previewToken(previewEntry(previewData()))->token();

    $this->get("/!/aether-email-builder/preview/source?token={$token}")->assertNotFound();
});

it('makes live preview tokens with the live preview handler', function (): void {
    expect(previewToken(previewEntry(previewData()))->handler())->toBe(LivePreviewHandler::class);
});
