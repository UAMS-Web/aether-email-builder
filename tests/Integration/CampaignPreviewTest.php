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
        ->and($page)->toMatch('/<pre class="text"[^>]*>[^<]*Saved paragraph/');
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
