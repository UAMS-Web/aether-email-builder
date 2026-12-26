<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request as SendyRequest;
use Illuminate\Support\Facades\Http;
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

beforeEach(function (): void {
    signupConfigure();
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
        ->toThrow(RuntimeException::class, "Sendy could not say whether a recipient may be sent to on the list 'LIST-A'.");
});

it('gives a one-off recipient a link that unsubscribes them from every list of the site, at once', function (): void {
    oneOffRegistry(['aeb-a' => ['LIST-A', 'default'], 'aeb-b' => ['LIST-B', 'default'], 'aeb-x' => ['LIST-X', 'other']]);
    signupFakeSendy();
    $link = app(UnsubscribeLinks::class)->link(new Recipient('pat@example.org'), oneOffSend([new Recipient('pat@example.org')]));

    expect(app(UnsubscribeLinks::class))->toBeInstanceOf(SiteUnsubscribeLinks::class);
    $this->get($link)->assertOk()->assertSee('List aeb-a')->assertSee('List aeb-b');
    $this->post($link)->assertOk()->assertSee('You are unsubscribed')->assertSee('List aeb-a, List aeb-b');

    Http::assertSentCount(2);
    foreach (['LIST-A', 'LIST-B'] as $list) {
        Http::assertSent(fn (SendyRequest $request): bool => str_ends_with($request->url(), '/unsubscribe') && $request->data() === ['email' => 'pat@example.org', 'list' => $list, 'boolean' => 'true']);
    }
});

it('refuses a link naming a registry list that is gone or of another site, rather than reporting an unsubscribe', function (): void {
    oneOffRegistry(['aeb-a' => ['LIST-A', 'default'], 'aeb-x' => ['LIST-X', 'other']]);
    Entry::partialMock()->shouldReceive('find')->with('aeb-gone')->andReturn(null);
    signupFakeSendy();

    foreach (['aeb-gone', 'aeb-x'] as $id) {
        $link = signupLinks()->unsubscribe('pat@example.org', 'default', [SiteUnsubscribeLinks::REGISTRY_PREFIX.'aeb-a', SiteUnsubscribeLinks::REGISTRY_PREFIX.$id]);
        $this->post($link)->assertStatus(409)->assertSee('This link names a list we no longer have.');
    }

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
