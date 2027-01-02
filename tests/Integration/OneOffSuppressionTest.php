<?php

declare(strict_types=1);

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\Client\Request as SendyRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Statamic\Entries\Entry as EntryObject;
use Statamic\Entries\EntryCollection;
use Statamic\Facades\Blink;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use UAMSWeb\Aether\EmailBuilder\Compiler\CompiledCampaign;
use UAMSWeb\Aether\EmailBuilder\Compiler\CompiledEmail;
use UAMSWeb\Aether\EmailBuilder\Dispatch\CampaignDispatcher;
use UAMSWeb\Aether\EmailBuilder\Dispatch\DispatchResult;
use UAMSWeb\Aether\EmailBuilder\Dispatch\DispatchState;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Recipient;
use UAMSWeb\Aether\EmailBuilder\Dispatch\RoutingDispatcher;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Sender;
use UAMSWeb\Aether\EmailBuilder\Dispatch\SendRecord;
use UAMSWeb\Aether\EmailBuilder\Dispatch\SendySuppression;
use UAMSWeb\Aether\EmailBuilder\Dispatch\SiteUnsubscribeLinks;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Suppression;
use UAMSWeb\Aether\EmailBuilder\Dispatch\UnsubscribeLinks;
use UAMSWeb\Aether\EmailBuilder\Lists\CampaignList;
use UAMSWeb\Aether\EmailBuilder\Lists\CampaignLists;
use UAMSWeb\Aether\EmailBuilder\Sending\SendStore;
use UAMSWeb\Aether\EmailBuilder\Tests\Support\TemporaryPaths;

require_once __DIR__.'/signup-helpers.php';

/**
 * A one-off send is checked against every registered list of its site, and its unsubscribe link leaves them all.
 *
 * @command  vendor/bin/pest tests/Integration/OneOffSuppressionTest.php
 */

/**
 * Registry entries, built in memory and never saved, which the registry lists and finds.
 *
 * @param  array<string, array{0: string, 1: string, 2?: bool}>  $lists  The Sendy list ID and site of each, and whether it is published, by entry ID.
 */
function oneOffRegistry(array $lists): void
{
    $collection = Collection::make('campaign_lists');
    Blink::put('collection-campaign_lists', $collection);
    $entries = [];
    foreach ($lists as $id => $list) {
        $entry = Entry::make();
        if (! $entry instanceof EntryObject) {
            throw new RuntimeException('Statamic made no entry.');
        }

        $entry->id($id);
        $entry->collection($collection);
        $entry->locale($list[1]);
        $entry->published($list[2] ?? true);
        $entry->data(['title' => "List {$id}", 'sendy_list_id' => $list[0]]);
        Entry::partialMock()->shouldReceive('find')->with($id)->andReturn($entry);
        $entries[] = $entry;
    }

    Entry::partialMock()->shouldReceive('whereCollection')->with('campaign_lists')->andReturn(EntryCollection::make($entries));
}

/**
 * A one-off send record from the default site.
 *
 * @param  list<Recipient>  $recipients  The recipients.
 */
function oneOffSend(array $recipients): SendRecord
{
    return new SendRecord('send-1', 'Clinic hours', new CompiledCampaign('Hi', '', new CompiledEmail('<p>Hi</p>'), 'Hi'), [], new Sender('UAMS Clinic', 'clinic@example.org', 'clinic@example.org'), recipients: $recipients, site: 'default');
}

/**
 * The send store's disk for this test: a folder of its own, so parallel workers never share one.
 */
function oneOffDisk(): Filesystem
{
    $disk = app('aeb-one-off-disk');
    if (! $disk instanceof Filesystem) {
        throw new RuntimeException('No disk was bound for this test.');
    }

    return $disk;
}

beforeEach(function (): void {
    signupConfigure();
    $disk = Storage::build(['driver' => 'local', 'root' => TemporaryPaths::make('aeb-opt-outs')]);
    app()->instance('aeb-one-off-disk', $disk);
    app()->instance(SendStore::class, new SendStore($disk));
});

it('lists every published list of a site, and no other site’s or unpublished one', function (): void {
    oneOffRegistry(['aeb-a' => ['LIST-A', 'default'], 'aeb-b' => ['LIST-B', 'other'], 'aeb-c' => ['LIST-C', 'default', false], 'aeb-d' => ['LIST-D', 'default']]);

    expect(array_map(static fn (CampaignList $list): string => $list->sendyListId, app(CampaignLists::class)->inSite('default')))->toBe(['LIST-A', 'LIST-D']);
});

it('drops a recipient unsubscribed, bounced or complained on any list of the site, and keeps a soft bounce or a stranger', function (): void {
    oneOffRegistry(['aeb-a' => ['LIST-A', 'default'], 'aeb-b' => ['LIST-B', 'default'], 'aeb-x' => ['LIST-X', 'other']]);
    $standing = [
        'unsub@example.org' => ['LIST-B' => 'Unsubscribed'],
        'bounce@example.org' => ['LIST-A' => 'Bounced'],
        'spam@example.org' => ['LIST-A' => 'Complained'],
        'soft@example.org' => ['LIST-A' => 'Soft bounced'],
        'elsewhere@example.org' => ['LIST-X' => 'Unsubscribed'],
        'fan@example.org' => ['LIST-A' => 'Subscribed'],
    ];
    Http::fake(function (SendyRequest $request) use ($standing) {
        $email = $request->data()['email'] ?? null;
        $list = $request->data()['list_id'] ?? null;
        if (! is_string($email) || ! is_string($list)) {
            return Http::response('Email does not exist in list');
        }

        return Http::response($standing[$email][$list] ?? 'Email does not exist in list');
    });
    $recipients = array_map(static fn (string $email): Recipient => new Recipient($email), [...array_keys($standing), 'new@example.org']);

    $kept = app(Suppression::class)->keep($recipients, 'default');

    expect(app(Suppression::class))->toBeInstanceOf(SendySuppression::class)
        ->and(array_map(static fn (Recipient $recipient): string => $recipient->email, $kept))->toBe(['soft@example.org', 'elsewhere@example.org', 'fan@example.org', 'new@example.org']);
    Http::assertNotSent(fn (SendyRequest $request): bool => ($request->data()['list_id'] ?? null) === 'LIST-X');
});

it('refuses to guess when Sendy cannot say, naming the list and not the address', function (): void {
    oneOffRegistry(['aeb-a' => ['LIST-A', 'default']]);
    Http::fake(['*' => Http::response('Invalid API key')]);

    expect(fn (): array => app(Suppression::class)->keep([new Recipient('pat@example.org')], 'default'))
        ->toThrow(RuntimeException::class, "Sendy could not say whether every recipient may be sent to: Sendy could not read a status on the list 'LIST-A': Invalid API key");
});

it('drops a recipient who opted out of the site’s one-off sends without asking Sendy, and only on that site', function (): void {
    oneOffRegistry(['aeb-a' => ['LIST-A', 'default']]);
    Http::fake(['*' => Http::response('Email does not exist in list')]);
    app(SendStore::class)->optOut('default', ' Pat@Example.org ');
    $recipients = [new Recipient('pat@example.org'), new Recipient('lee@example.org')];

    expect(array_map(static fn (Recipient $recipient): string => $recipient->email, app(Suppression::class)->keep($recipients, 'default')))->toBe(['lee@example.org'])
        ->and(app(SendStore::class)->optedOut('other', 'pat@example.org'))->toBeFalse();
    Http::assertSentCount(1);
    Http::assertNotSent(fn (SendyRequest $request): bool => ($request->data()['email'] ?? null) === 'pat@example.org');
});

it('checks only the opt-out record on a site with no registered list', function (): void {
    oneOffRegistry(['aeb-x' => ['LIST-X', 'other'], 'aeb-n' => ['', 'default']]);
    Http::fake();
    app(SendStore::class)->optOut('default', 'pat@example.org');

    expect(array_map(static fn (Recipient $recipient): string => $recipient->email, app(Suppression::class)->keep([new Recipient('pat@example.org'), new Recipient('lee@example.org')], 'default')))->toBe(['lee@example.org']);
    Http::assertNothingSent();
});

it('checks every recipient on every list, and asks Sendy several at a time', function (): void {
    oneOffRegistry(['aeb-a' => ['LIST-A', 'default'], 'aeb-b' => ['LIST-B', 'default']]);
    Http::fake(['*' => Http::response('Subscribed')]);
    $recipients = array_map(static fn (int $n): Recipient => new Recipient("r{$n}@example.org"), range(1, 25));

    expect(app(Suppression::class)->keep($recipients, 'default'))->toHaveCount(25);
    Http::assertSentCount(50);
    foreach ($recipients as $recipient) {
        foreach (['LIST-A', 'LIST-B'] as $list) {
            Http::assertSent(fn (SendyRequest $request): bool => $request->data() === ['api_key' => 'test-api-key', 'email' => $recipient->email, 'list_id' => $list]);
        }
    }
});

it('gives a one-off recipient a link that unsubscribes them from every list of the site, at once', function (): void {
    oneOffRegistry(['aeb-a' => ['LIST-A', 'default'], 'aeb-b' => ['LIST-B', 'default'], 'aeb-x' => ['LIST-X', 'other']]);
    signupFakeSendy();
    $link = app(UnsubscribeLinks::class)->link(new Recipient('pat@example.org'), oneOffSend([new Recipient('pat@example.org')]));

    expect(app(UnsubscribeLinks::class))->toBeInstanceOf(SiteUnsubscribeLinks::class);
    $this->get($link)->assertOk()->assertSee('List aeb-a')->assertSee('List aeb-b');
    $this->post($link)->assertOk()->assertSee('You are unsubscribed')->assertSee('We will not email you directly again.')->assertSee('List aeb-a, List aeb-b');

    Http::assertSentCount(2);
    foreach (['LIST-A', 'LIST-B'] as $list) {
        Http::assertSent(fn (SendyRequest $request): bool => str_ends_with($request->url(), '/unsubscribe') && $request->data() === ['email' => 'pat@example.org', 'list' => $list, 'boolean' => 'true']);
    }

    $stored = implode('', array_map(static fn (string $file): string => $file.oneOffDisk()->get($file), oneOffDisk()->allFiles()));
    expect(app(SendStore::class)->optedOut('default', 'pat@example.org'))->toBeTrue()
        ->and(oneOffDisk()->allFiles())->toBe(['aether-email-builder/opt-outs/default/'.hash('sha256', 'pat@example.org').'.json'])
        ->and($stored)->not->toContain('pat@');
});

it('keeps the opt-out of a one-off recipient who is on none of the lists, so the next one-off skips them', function (): void {
    oneOffRegistry(['aeb-a' => ['LIST-A', 'default']]);
    Http::fake(['*/unsubscribe' => Http::response('Email does not exist.'), '*' => Http::response('Email does not exist in list')]);
    $link = app(UnsubscribeLinks::class)->link(new Recipient('stranger@example.org'), oneOffSend([new Recipient('stranger@example.org')]));

    $this->post($link)->assertOk()->assertSee('We will not email you directly again.');

    expect(app(Suppression::class)->keep([new Recipient('stranger@example.org'), new Recipient('lee@example.org')], 'default'))->toHaveCount(1);
});

it('says so and records nothing as left when the opt-out cannot be stored', function (): void {
    oneOffRegistry(['aeb-a' => ['LIST-A', 'default']]);
    signupFakeSendy();
    $disk = Mockery::mock(Filesystem::class);
    $disk->shouldReceive('put')->andReturn(false);
    if (! $disk instanceof Filesystem) {
        throw new RuntimeException('Mockery made no disk.');
    }

    app()->instance(SendStore::class, new SendStore($disk));

    $this->post(signupLinks()->unsubscribe('pat@example.org', 'default', [SiteUnsubscribeLinks::SITE_LISTS]))
        ->assertStatus(500)->assertSee('We could not make that change');

    Http::assertNothingSent();
});

it('leaves the lists the site has when the link is followed, not those it had when it was sent', function (): void {
    $link = signupLinks()->unsubscribe('pat@example.org', 'default', [SiteUnsubscribeLinks::SITE_LISTS]);
    oneOffRegistry(['aeb-b' => ['LIST-B', 'default'], 'aeb-c' => ['LIST-C', 'default'], 'aeb-n' => ['', 'default'], 'aeb-x' => ['LIST-X', 'other']]);
    signupFakeSendy();

    $this->post($link)->assertOk()->assertSee('List aeb-b, List aeb-c');

    Http::assertSentCount(2);
    Http::assertNotSent(fn (SendyRequest $request): bool => ($request->data()['list'] ?? null) === 'LIST-X');
});

it('records a one-off opt-out on a site with no list left, and leaves nothing in Sendy', function (): void {
    oneOffRegistry(['aeb-x' => ['LIST-X', 'other']]);
    signupFakeSendy();

    $page = $this->post(signupLinks()->unsubscribe('pat@example.org', 'default', [SiteUnsubscribeLinks::SITE_LISTS]))
        ->assertOk()->assertSee('We will not email you directly again.');

    expect((string) $page->getContent())->not->toContain('You will not receive');

    expect(app(SendStore::class)->optedOut('default', 'pat@example.org'))->toBeTrue();
    Http::assertNothingSent();
});

it('routes a one-off send to the mailer and a list send to the list service', function (): void {
    $dispatcher = static fn (string $service): CampaignDispatcher => new readonly class($service) implements CampaignDispatcher
    {
        public function __construct(private string $name) {}

        public function service(): string
        {
            return $this->name;
        }

        public function dispatch(SendRecord $record): DispatchResult
        {
            return new DispatchResult($this->name, $record->id, DispatchState::Sent);
        }
    };
    $routing = new RoutingDispatcher($dispatcher('Sendy'), $dispatcher('Mailer'));
    $listSend = new SendRecord('send-2', 'News', new CompiledCampaign('Hi', '', new CompiledEmail('<p>Hi</p>'), 'Hi'), ['LIST-A'], new Sender('UAMS News', 'news@example.org', 'news@example.org'));

    expect([$routing->service(), $routing->dispatch(oneOffSend([new Recipient('pat@example.org')]))->service, $routing->dispatch($listSend)->service])->toBe(['Sendy', 'Mailer', 'Sendy']);
});
