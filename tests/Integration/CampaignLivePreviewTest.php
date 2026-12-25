<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use Statamic\Contracts\Tokens\Token as TokenContract;
use Statamic\CP\LivePreview;
use Statamic\Entries\Collection as CollectionObject;
use Statamic\Entries\Entry as EntryObject;
use Statamic\Facades\Blink;
use Statamic\Facades\Collection as Collections;
use Statamic\Facades\Entry;
use Statamic\Facades\Token;
use Statamic\Tokens\Handlers\LivePreview as LivePreviewHandler;
use UAMSWeb\Aether\EmailBuilder\Preflight\Finding;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightCampaign;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRule;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRules;
use UAMSWeb\Aether\EmailBuilder\ServiceProvider;

/**
 * A campaign's live preview targets show its email, its text part and its preflight result, with unsaved changes, and only to a live preview token of a campaign.
 *
 * @command  vendor/bin/pest tests/Integration/CampaignLivePreviewTest.php
 */

require_once __DIR__.'/preview-helpers.php';

/**
 * A live preview token holding an entry, as the Control Panel makes one, with a name no other test worker uses.
 *
 * @param  EntryObject  $entry  The entry, with any unsaved values as supplements.
 */
function livePreviewToken(EntryObject $entry): TokenContract
{
    return livePreviewMade(app(LivePreview::class)->tokenize('aeb-'.bin2hex(random_bytes(8)), $entry));
}

/**
 * Note a token a test made, so it can be deleted; with none, hand back and forget every one noted.
 *
 * @param  TokenContract|null  $token  The token to note.
 * @return ($token is null ? list<TokenContract> : TokenContract)
 */
function livePreviewMade(?TokenContract $token = null): TokenContract|array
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
 * The address of a live preview target.
 *
 * @param  string  $part  `email`, `text` or `preflight`.
 * @param  TokenContract|null  $token  The token, or null for none.
 */
function livePreviewUrl(string $part, ?TokenContract $token = null): string
{
    return "/!/aether-email-builder/preview/{$part}".($token instanceof TokenContract ? '?token='.$token->token() : '');
}

/**
 * An entry's preview targets, by label.
 *
 * @param  EntryObject  $entry  The entry.
 * @return array<string, mixed>
 */
function livePreviewTargets(EntryObject $entry): array
{
    $targets = $entry->previewTargets();
    if (! $targets instanceof Collection) {
        throw new RuntimeException('The entry has no preview targets.');
    }

    /** @var array<string, mixed> */
    return $targets->pluck('url', 'label')->all();
}

afterEach(function (): void {
    // Remove the tokens a test made, which are files the workers share a directory for
    foreach (livePreviewMade() as $token) {
        $token->delete();
    }
});

it('offers the email, its text part and its preflight result as preview targets of a campaign', function (): void {
    expect(livePreviewTargets(previewEntry(previewData())))->toMatchArray([
        'Email' => '/!/aether-email-builder/preview/email',
        'Plain text' => '/!/aether-email-builder/preview/text',
        'Preflight' => '/!/aether-email-builder/preview/preflight',
    ]);
});

it('leaves the preview page as the preview where the collection has no route, where Statamic offers no live preview', function (): void {
    previewAsSuper();
    $entry = previewEntry(previewData());
    $collection = $entry->collection();
    if (! $collection instanceof CollectionObject) {
        throw new RuntimeException('The entry has no collection.');
    }

    $without = $entry->livePreviewUrl();
    $this->get(previewUrl($entry))->assertOk();
    $collection->routes('/campaigns/{slug}');
    $entry->slug('spring');

    expect($without)->toBeNull()
        ->and($entry->livePreviewUrl())->toBeString();
});

it('shows the email and its text part as the editor holds them, unsaved values included', function (): void {
    $entry = previewEntry(previewData());
    $entry->setSupplement('subject', 'Unsaved subject');
    $entry->setSupplement('email_builder', [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Unsaved paragraph']]]]);

    $token = livePreviewToken($entry);

    $email = $this->get(livePreviewUrl('email', $token));
    $text = $this->get(livePreviewUrl('text', $token));

    $email->assertOk()->assertHeader('Content-Type', 'text/html; charset=UTF-8')->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($email->headers->get('Content-Security-Policy'))->toBe("default-src 'none'; img-src http: https: data:; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'")
        ->and($email->getContent())->toContain('<title>Unsaved subject</title>')
        ->and($email->getContent())->toContain('Unsaved paragraph')
        ->and($email->getContent())->not->toContain('Saved paragraph');
    $text->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8')->assertHeader('Referrer-Policy', 'no-referrer');
    expect($text->getContent())->toContain('Unsaved paragraph')
        ->and($text->getContent())->not->toContain('Saved paragraph');
});

it('shows each merge tag with its sample value, as the preview page does', function (): void {
    $entry = previewEntry(previewData());
    $entry->setSupplement('email_builder', [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Hello {{ first_name }}']]]]);

    $token = livePreviewToken($entry);

    expect($this->get(livePreviewUrl('email', $token))->getContent())->toContain('Hello Alex')->not->toContain('%%merge:')
        ->and($this->get(livePreviewUrl('text', $token))->getContent())->toContain('Hello Alex')->not->toContain('%%merge:');
});

it('shows the preflight result with the unsaved values, each finding with its rule and authority', function (): void {
    $entry = previewEntry(previewData());
    $entry->setSupplement('subject', 'RE: <b>news</b>');

    $page = $this->get(livePreviewUrl('preflight', livePreviewToken($entry)));

    $page->assertOk()->assertHeader('Content-Type', 'text/html; charset=UTF-8')->assertHeader('Referrer-Policy', 'no-referrer');
    expect($page->getContent())->toContain('This campaign cannot be sent until the 2 blockers below are fixed.')
        ->and($page->getContent())->toContain('<h1>Preflight</h1>')
        ->and($page->getContent())->toContain('<h2 style=')
        ->and($page->getContent())->toContain('<code>generic.postal_address</code>')
        ->and($page->getContent())->toContain('The subject starts with &#039;RE:&#039;');
});

it('escapes every part of a finding on the preflight target', function (): void {
    app(PreflightRules::class)->add(new class implements PreflightRule
    {
        public function check(PreflightCampaign $campaign): array
        {
            return [Finding::warning('<i>rule</i>', '<i>message</i>', '<i>authority</i>')];
        }
    });

    $page = (string) $this->get(livePreviewUrl('preflight', livePreviewToken(previewEntry(previewData()))))->getContent();

    expect($page)->toContain('<code>&lt;i&gt;rule&lt;/i&gt;</code>: &lt;i&gt;authority&lt;/i&gt;')
        ->and($page)->toContain('&lt;i&gt;message&lt;/i&gt;</p>')
        ->and($page)->not->toContain('<i>');
});

it('says a campaign that passes may be sent, and lists its warnings', function (): void {
    config(['aether-email-builder.brand.default.postal_address' => "1 Main Street\nSpringfield"]);

    $page = $this->get(livePreviewUrl('preflight', livePreviewToken(previewEntry(['preheader' => ''] + previewData()))))->getContent();

    expect($page)->toContain('Nothing blocks this campaign from being sent. Read the warnings below before sending.')
        ->and($page)->toContain('<code>generic.preheader</code>');
});

it('shows the preflight result in place of a campaign that does not compile', function (string $part): void {
    $entry = previewEntry(previewData());
    $entry->setSupplement('email_builder', [['type' => 'set', 'attrs' => ['id' => 'b', 'values' => ['type' => 'email_button', 'label' => 'Go', 'url' => 'javascript:alert(1)']]]]);

    $page = $this->get(livePreviewUrl($part, livePreviewToken($entry)));

    $page->assertOk()->assertHeader('Content-Type', 'text/html; charset=UTF-8');
    expect($page->getContent())->toContain('<code>campaign.compiles</code>');
})->with(['email', 'text']);

it('shows nothing without a live preview token of a campaign', function (Closure $token): void {
    $made = $token();

    $this->get(is_string($made) ? livePreviewUrl('email').$made : livePreviewUrl('email'))->assertNotFound();
})->with([
    'no token' => [fn (): string => ''],
    'an empty token' => [fn (): string => '?token='],
    'an unknown token' => [fn (): string => '?token=aeb-unknown'],
    'a token of another kind holding a campaign' => [function (): string {
        // Another handler's token, under a name a live preview also cached a campaign for
        $live = livePreviewToken(previewEntry(previewData()));
        $live->delete();

        $token = livePreviewMade(Token::make($live->token(), 'App\\Handlers\\Other'));
        $token->save();

        return '?token='.$token->token();
    }],
    'a live preview of an entry in another collection' => [fn (): string => '?token='.livePreviewToken(previewEntry(['title' => 'About'], 'pages'))->token()],
]);

it('serves only the three parts', function (): void {
    $this->get(livePreviewUrl('source', livePreviewToken(previewEntry(previewData()))))->assertNotFound();
});

it('starts no session, so the token in the address is stored nowhere', function (): void {
    $response = $this->get(livePreviewUrl('email', livePreviewToken(previewEntry(previewData()))));

    $response->assertOk();

    expect($response->headers->getCookies())->toBe([]);
});

it('leaves out an empty action route prefix rather than writing a protocol-relative address', function (): void {
    config(['statamic.routes.action' => '']);
    new ServiceProvider(app())->bootAddon();

    expect(livePreviewTargets(previewEntry(previewData()))['Email'] ?? null)->toBe('/aether-email-builder/preview/email');
});

it('makes live preview tokens with the live preview handler, as the targets require', function (): void {
    expect(livePreviewToken(previewEntry(previewData()))->handler())->toBe(LivePreviewHandler::class);
});

it('checks the rich-text links the editor holds, not the saved ones, on the preflight target', function (): void {
    $pages = Collections::make('pages');
    Blink::put('collection-pages', $pages);
    $draft = Entry::make();
    if (! $draft instanceof EntryObject) {
        throw new RuntimeException('Statamic made no entry.');
    }

    $draft->id('aeb-live-draft');
    $draft->collection($pages);
    $draft->published(false);
    $draft->data(['title' => 'Clinic hours']);
    Entry::partialMock()->shouldReceive('find')->with('aeb-live-draft')->andReturn($draft);
    $linked = [['type' => 'paragraph', 'content' => [['type' => 'text', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'statamic://entry::aeb-live-draft']]], 'text' => 'the clinic hours']]]];
    $plain = previewData()['email_builder'];
    $blocker = e("Block 0's rich text links to the entry 'Clinic hours', which is draft.");

    $added = previewEntry(previewData());
    $added->setSupplement('email_builder', $linked);

    $removed = previewEntry(['email_builder' => $linked] + previewData());
    $removed->setSupplement('email_builder', $plain);

    expect($this->get(livePreviewUrl('preflight', livePreviewToken($added)))->getContent())->toContain($blocker)
        ->and($this->get(livePreviewUrl('preflight', livePreviewToken($removed)))->getContent())->not->toContain('which is draft');
});

it('leaves out an action route prefix set to null, as Statamic groups the routes under none', function (): void {
    config(['statamic.routes.action' => null]);
    new ServiceProvider(app())->bootAddon();

    expect(livePreviewTargets(previewEntry(previewData()))['Email'] ?? null)->toBe('/aether-email-builder/preview/email');
});
