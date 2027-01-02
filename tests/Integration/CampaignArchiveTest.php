<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Psr\Log\NullLogger;
use Statamic\Entries\Entry as EntryObject;
use Statamic\Facades\Blink;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Statamic\Http\Middleware\AddViewPaths;
use Statamic\Http\Middleware\Localize;
use UAMSWeb\Aether\EmailBuilder\Archive\ArchivedEmail;
use UAMSWeb\Aether\EmailBuilder\Archive\ArchivedSend;
use UAMSWeb\Aether\EmailBuilder\Archive\ArchivePages;
use UAMSWeb\Aether\EmailBuilder\Compiler\CampaignCompiler;
use UAMSWeb\Aether\EmailBuilder\Dispatch\CampaignDispatcher;
use UAMSWeb\Aether\EmailBuilder\Dispatch\DispatchResult;
use UAMSWeb\Aether\EmailBuilder\Dispatch\DispatchState;
use UAMSWeb\Aether\EmailBuilder\Dispatch\LogDispatcher;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Senders;
use UAMSWeb\Aether\EmailBuilder\Dispatch\SendRecord;
use UAMSWeb\Aether\EmailBuilder\Dns\DnsResolver;
use UAMSWeb\Aether\EmailBuilder\Jobs\DispatchCampaignSend;
use UAMSWeb\Aether\EmailBuilder\MergeTags\MergeTagRegistry;
use UAMSWeb\Aether\EmailBuilder\Sending\CampaignSending;
use UAMSWeb\Aether\EmailBuilder\Sending\SendStore;
use UAMSWeb\Aether\EmailBuilder\Tests\Support\TemporaryPaths;

/**
 * A sent campaign has a public page, at an address known before the send, showing the email
 * as it was frozen; an unsent one has none. A one-off send has a page as a list send does.
 *
 * @command  vendor/bin/pest tests/Integration/CampaignArchiveTest.php
 */

/**
 * A campaign ready to send, with a list of its own, built in memory and never saved.
 *
 * @param  array<string, mixed>  $data  Data to set over the ready campaign's.
 */
function archiveCampaign(array $data = []): EntryObject
{
    $lists = Collection::make('campaign_lists');
    $campaigns = Collection::make('campaigns');
    Blink::put('collection-campaign_lists', $lists);
    Blink::put('collection-campaigns', $campaigns);

    $list = Entry::make();
    $entry = Entry::make();
    if (! $list instanceof EntryObject || ! $entry instanceof EntryObject) {
        throw new RuntimeException('Statamic made no entry.');
    }

    $list->id('aeb-list-archive');
    $list->collection($lists);
    $list->data(['title' => 'Monthly news', 'sendy_list_id' => 'sendy-news']);

    $entry->id('aeb-archived-'.bin2hex(random_bytes(4)));
    $entry->collection($campaigns);
    $entry->blueprint('newsletter');
    $entry->data([
        'title' => 'Spring',
        'subject' => 'Spring news for {{ first_name }}',
        'preheader' => 'Clinic hours',
        'email_builder' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Saved paragraph for {{ first_name }}']]]],
        'author' => 'aeb-author',
        'lists' => ['aeb-list-archive'],
        'sender' => 'news',
        'tracking' => 'aggregate',
        ...$data,
    ]);

    Entry::partialMock()->shouldReceive('find')->with($entry->id())->andReturn($entry);
    Entry::partialMock()->shouldReceive('find')->with('aeb-list-archive')->andReturn($list);

    return $entry;
}

/**
 * A campaign's identifier.
 *
 * @param  EntryObject  $campaign  The campaign.
 */
function archiveId(EntryObject $campaign): string
{
    $id = $campaign->id();

    return is_string($id) ? $id : throw new RuntimeException('The campaign has no identifier.');
}

/**
 * Approve and send a campaign, returning the send's identifier.
 *
 * A scheduled one is handed over before its time, so the service holds it.
 *
 * @param  EntryObject  $campaign  The campaign.
 */
function archiveSend(EntryObject $campaign): string
{
    $sending = app(CampaignSending::class);
    $sending->approve($campaign, 'aeb-approver');
    Queue::fake();
    config(['queue.default' => 'database']);
    $id = $sending->send($campaign, 'aeb-sender');
    new DispatchCampaignSend($id)->handle(app(SendStore::class), app(CampaignDispatcher::class), $sending);

    return $id;
}

beforeEach(function (): void {
    config([
        'aether-email-builder.brand.default.postal_address' => "100 Main Street\nSpringfield, AR 72000",
        'aether-email-builder.sending.senders' => ['news' => ['name' => 'UAMS News', 'email' => 'news@example.org']],
        'aether-email-builder.sending.dkim_selectors' => ['example.org' => ['s1']],
    ]);
    app()->forgetInstance(Senders::class);
    app()->instance(SendStore::class, new SendStore(Storage::build(['driver' => 'local', 'root' => TemporaryPaths::make('aeb-archive')])));
    app()->instance(DnsResolver::class, new class implements DnsResolver
    {
        public function txt(string $host): array
        {
            return match ($host) {
                'example.org' => ['v=spf1 ~all'],
                '_dmarc.example.org' => ['v=DMARC1; p=none'],
                's1._domainkey.example.org' => ['v=DKIM1; p=MIGf'],
                default => [],
            };
        }
    });
    app()->instance(CampaignDispatcher::class, new LogDispatcher(new NullLogger));
});

it('links the compiled email to the archive page, in both parts', function (): void {
    $campaign = archiveCampaign();
    $url = 'http://localhost/email-archive/'.archiveId($campaign);

    $compiled = app(CampaignCompiler::class)->compile($campaign);

    expect(ArchivePages::url('default', archiveId($campaign)))->toBe($url)
        ->and($compiled->html->html)->toContain('href="'.$url.'"')->toContain('View this email in your browser')
        ->and($compiled->text)->toStartWith('View this email in your browser: '.$url."\n\n");
});

it('writes no archive link with the archive off', function (): void {
    config(['aether-email-builder.archive.enabled' => false]);

    $compiled = app(CampaignCompiler::class)->compile(archiveCampaign());

    expect($compiled->html->html)->not->toContain('email-archive')->not->toContain('View this email in your browser')
        ->and($compiled->text)->not->toContain('email-archive');
});

it('takes every page down with the archive off', function (): void {
    $campaign = archiveCampaign();
    archiveSend($campaign);
    config(['aether-email-builder.archive.enabled' => false]);

    test()->get('/email-archive/'.archiveId($campaign))->assertNotFound();
});

it('serves a sent campaign’s page from the frozen email, with its canonical and OpenGraph tags', function (): void {
    $campaign = archiveCampaign();
    $url = 'http://localhost/email-archive/'.archiveId($campaign);
    archiveSend($campaign);

    // Editing the campaign after the send changes nothing the page shows
    $campaign->set('subject', 'Edited later');
    $campaign->set('email_builder', [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Edited paragraph']]]]);

    $page = test()->get('/email-archive/'.archiveId($campaign))->assertOk();
    $html = (string) $page->getContent();

    expect($html)
        ->toContain('<h1>Spring news for there</h1>')
        ->toContain('<title>Spring news for there</title>')
        ->toContain('Saved paragraph for there')
        ->toContain('<link rel="canonical" href="'.$url.'">')
        ->toContain('<meta property="og:url" content="'.$url.'">')
        ->toContain('<meta property="og:title" content="Spring news for there">')
        ->toContain('<meta property="og:description" content="Clinic hours">')
        ->toContain('100 Main Street')
        ->not->toContain('Edited')
        ->not->toContain('%%merge')
        ->not->toContain('[unsubscribe]')
        ->not->toContain(rawurlencode('[unsubscribe]'))
        ->not->toContain('Unsubscribe')
        ->not->toContain('View this email in your browser')
        ->not->toContain('aeb-preheader')
        ->not->toContain('noindex')
        ->and(substr_count($html, '<html'))->toBe(1)
        ->and($page->headers->get('X-Robots-Tag'))->toBeNull();
});

it('escapes the subject and preheader wherever the page prints them', function (): void {
    $campaign = archiveCampaign(['subject' => 'Ages <5 & "over"', 'preheader' => '<script>alert(1)</script>']);
    archiveSend($campaign);

    $html = (string) test()->get('/email-archive/'.archiveId($campaign))->assertOk()->getContent();

    expect($html)->toContain('<h1>Ages &lt;5 &amp; &quot;over&quot;</h1>')
        ->toContain('<title>Ages &lt;5 &amp; &quot;over&quot;</title>')
        ->not->toContain('<script>')
        ->not->toContain('&amp;lt;');
});

it('never publishes a send made while the archive was off, once it is on again', function (): void {
    config(['aether-email-builder.archive.enabled' => false]);
    $campaign = archiveCampaign();
    archiveSend($campaign);
    config(['aether-email-builder.archive.enabled' => true]);

    test()->get('/email-archive/'.archiveId($campaign))->assertNotFound();
});

it('shows the send that went out last, though it was handed over first', function (): void {
    app()->instance(CampaignDispatcher::class, new class implements CampaignDispatcher
    {
        public function service(): string
        {
            return 'test';
        }

        public function dispatch(SendRecord $record): DispatchResult
        {
            return new DispatchResult('test', 'ref', $record->sendAt instanceof DateTimeImmutable ? DispatchState::Scheduled : DispatchState::Sent);
        }
    });
    $campaign = archiveCampaign(['subject' => 'Scheduled news', 'send_at' => '2099-01-01 09:05']);
    archiveSend($campaign);
    $campaign->set('subject', 'Early note');
    $campaign->set('send_at', null);
    archiveSend($campaign);
    $path = '/email-archive/'.archiveId($campaign);

    expect((string) test()->get($path)->getContent())->toContain('<h1>Early note</h1>');
    test()->travelTo(new DateTimeImmutable('2100-01-02'));
    expect((string) test()->get($path)->getContent())->toContain('<h1>Scheduled news</h1>');
});

it('points a web version link at the page, and evaluates no template syntax in the content', function (): void {
    $link = fn (string $href, string $text): array => ['type' => 'text', 'text' => $text, 'marks' => [['type' => 'link', 'attrs' => ['href' => $href]]]];
    $campaign = archiveCampaign(['email_builder' => [['type' => 'paragraph', 'content' => [$link('[webversion]', 'Read online'), ['type' => 'text', 'text' => ' {{ config:app:key }}']]]]]);
    archiveSend($campaign);
    $url = 'http://localhost/email-archive/'.archiveId($campaign);

    $html = (string) test()->get('/email-archive/'.archiveId($campaign))->assertOk()->getContent();

    expect($html)->toMatch('#<a[^>]*href="'.preg_quote($url, '#').'"[^>]*>Read online</a>#')
        ->toContain('{{ config:app:key }}')
        ->not->toContain(config()->string('app.key'));
});

it('keeps only the text of an unsubscribe link written outside the footer', function (): void {
    $email = new ArchivedEmail(MergeTagRegistry::withDefaults(), '[unsubscribe]');
    $send = new ArchivedSend('default', 'S', '', '<html><body><p>Or <a href="'.rawurlencode('[unsubscribe]').'">leave <b>here</b></a>.</p></body></html>');

    expect($email->fragment($send, 'http://localhost/x'))->toBe('<p>Or leave <b>here</b>.</p>');
});

it('takes a relative site’s address from the app’s URL, not from the request', function (): void {
    Site::setSites(['default' => ['name' => 'UAMS Health', 'url' => '/', 'locale' => 'en_US']]);
    $campaign = archiveCampaign();
    archiveSend($campaign);
    $path = '/email-archive/'.archiveId($campaign);

    test()->get('http://evil.test'.$path)->assertNotFound();
    test()->get('http://localhost'.$path)->assertOk();
});

it('writes the site’s language on the page as a language tag', function (): void {
    Site::setSites(['default' => ['name' => 'UAMS Health', 'url' => 'http://localhost/', 'locale' => 'en_US', 'lang' => 'en_US']]);
    $campaign = archiveCampaign();
    archiveSend($campaign);

    test()->get('http://localhost/email-archive/'.archiveId($campaign))->assertOk()->assertSee('<html lang="en-US">', false);
});

it('writes no link where the site serves no web route', function (): void {
    config(['statamic.routes.enabled' => false]);

    expect(ArchivePages::enabled())->toBeFalse();
});

it('serves the page in the site’s own locale and views, as its other pages are', function (): void {
    foreach (['aether-email-builder.archive', 'aether-email-builder.archive.site'] as $name) {
        $route = Route::getRoutes()->getByName($name) ?? throw new RuntimeException("There is no route {$name}.");

        expect($route->gatherMiddleware())->toContain(Localize::class, AddViewPaths::class);
    }
});

it('records a send that went out though its page cannot be listed', function (): void {
    $disk = Storage::build(['driver' => 'local', 'root' => TemporaryPaths::make('aeb-archive')]);
    app()->instance(SendStore::class, new SendStore($disk, 'sends'));
    $campaign = archiveCampaign();
    $disk->put('sends/archive/'.archiveId($campaign).'.json', 'not json');
    Log::shouldReceive('error')->once();

    $send = archiveSend($campaign);

    expect(app(SendStore::class)->record($send))->not->toBeNull();
});

it('answers at its address with a trailing slash', function (): void {
    $campaign = archiveCampaign();
    archiveSend($campaign);

    // Handle the request directly, since the test client strips the slash
    $response = app(Kernel::class)->handle(Request::create('http://localhost/email-archive/'.archiveId($campaign).'/'));

    expect($response->getStatusCode())->toBe(200);
});

it('wraps a long word in the email and in the page heading, so a narrow screen need not scroll sideways', function (): void {
    $campaign = archiveCampaign();
    archiveSend($campaign);

    $html = (string) test()->get('/email-archive/'.archiveId($campaign))->assertOk()->getContent();

    expect($html)->toMatch('#<td class="aeb-cell[^"]*"[^>]*overflow-wrap: anywhere; word-break: break-word;#')
        ->toContain('.aeb-archive > h1 { overflow-wrap: anywhere; }');
});

it('has no page for a campaign that is unsent, or only approved', function (): void {
    $campaign = archiveCampaign();
    test()->get('/email-archive/'.archiveId($campaign))->assertNotFound();

    app(CampaignSending::class)->approve($campaign, 'aeb-approver');
    test()->get('/email-archive/'.archiveId($campaign))->assertNotFound();
});

it('has a page only once the service has taken the send, and past its time when scheduled', function (DispatchState $state, ?string $sendAt, int $status): void {
    app()->instance(CampaignDispatcher::class, new readonly class($state) implements CampaignDispatcher
    {
        public function __construct(private DispatchState $state) {}

        public function service(): string
        {
            return 'test';
        }

        public function dispatch(SendRecord $send): DispatchResult
        {
            return new DispatchResult('test', 'ref', $this->state);
        }
    });
    $campaign = archiveCampaign($sendAt === null ? [] : ['send_at' => $sendAt]);
    archiveSend($campaign);

    test()->get('/email-archive/'.archiveId($campaign))->assertStatus($status);
    if ($sendAt !== null) {
        test()->travelTo(new DateTimeImmutable('2100-01-02'));
        test()->get('/email-archive/'.archiveId($campaign))->assertOk();
    }
})->with([
    'sent' => [DispatchState::Sent, null, 200],
    'queued' => [DispatchState::Queued, null, 200],
    'scheduled for later' => [DispatchState::Scheduled, '2099-01-01 09:05', 404],
]);

it('gives a one-off send a page as a list send has one, holding none of its addresses', function (): void {
    $campaign = archiveCampaign(['audience' => CampaignSending::TO_ADDRESSES, 'lists' => []]);
    app(CampaignSending::class)->setRecipients($campaign, 'Pat Person <person@example.org>', 'aeb-author');
    archiveSend($campaign);

    $html = (string) test()->get('/email-archive/'.archiveId($campaign))->assertOk()->getContent();

    expect($html)->toContain('Saved paragraph for there')
        ->not->toContain('person@example.org')
        ->not->toContain('Pat');
});

it('answers only at the campaign’s own address, and not once the campaign is deleted', function (): void {
    Site::setSites(['default' => ['name' => 'UAMS Health', 'url' => 'http://localhost/', 'locale' => 'en_US']]);
    $campaign = archiveCampaign();
    $send = archiveSend($campaign);
    $id = archiveId($campaign);

    test()->get('/other/email-archive/'.$id)->assertNotFound();
    test()->get('http://elsewhere.test/email-archive/'.$id)->assertNotFound();
    test()->get('http://localhost/email-archive/'.$id)->assertOk();

    // A send whose campaign entry is gone has no page: deleting a campaign takes it down
    $store = app(SendStore::class);
    $record = $store->record($send) ?? throw new RuntimeException('There is no send.');
    $copy = new SendRecord('aeb-send-gone', $record->title, $record->message, $record->listIds, $record->sender, site: $record->site);
    $store->freeze($copy, 'aeb-gone', 'default', 'aeb-sender', 'aeb-approver');
    $store->dispatched($copy->id, new DispatchResult('test', 'ref', DispatchState::Sent));
    Entry::partialMock()->shouldReceive('find')->with('aeb-gone')->andReturnNull();

    expect($store->archived('aeb-gone'))->not->toBeNull();
    test()->get('http://localhost/email-archive/aeb-gone')->assertNotFound();
});

it('serves a campaign of a site under a path at that site’s address alone', function (): void {
    Site::setSites([
        'default' => ['name' => 'UAMS Health', 'url' => 'http://localhost/', 'locale' => 'en_US'],
        'cardiology' => ['name' => 'Cardiology', 'url' => 'http://localhost/cardiology/', 'locale' => 'en_US'],
    ]);
    $campaign = archiveCampaign();
    $campaign->locale('cardiology');

    $list = Entry::find('aeb-list-archive');
    if (! $list instanceof EntryObject) {
        throw new RuntimeException('There is no list.');
    }

    $list->locale('cardiology');
    archiveSend($campaign);
    $id = archiveId($campaign);

    $page = test()->get('/cardiology/email-archive/'.$id)->assertOk();

    expect((string) $page->getContent())->toContain('<link rel="canonical" href="http://localhost/cardiology/email-archive/'.$id.'">');
    test()->get('/email-archive/'.$id)->assertNotFound();
});

it('serves the newest send that has gone out, not a later one still waiting for its time', function (): void {
    $campaign = archiveCampaign();
    archiveSend($campaign);

    app()->instance(CampaignDispatcher::class, new class implements CampaignDispatcher
    {
        public function service(): string
        {
            return 'test';
        }

        public function dispatch(SendRecord $send): DispatchResult
        {
            return new DispatchResult('test', 'ref', DispatchState::Scheduled);
        }
    });
    $campaign->set('subject', 'Summer news');
    $campaign->set('send_at', '2099-01-01 09:05');
    archiveSend($campaign);
    $path = '/email-archive/'.archiveId($campaign);

    expect((string) test()->get($path)->getContent())->toContain('<h1>Spring news for there</h1>');
    test()->travelTo(new DateTimeImmutable('2100-01-02'));
    expect((string) test()->get($path)->getContent())->toContain('<h1>Summer news</h1>');
});

it('shows the page inside the layout the host names', function (): void {
    $views = TemporaryPaths::make('aeb-layout');
    mkdir($views);
    file_put_contents($views.'/host_shell.antlers.html', '<html><head>{{ archive_head }}</head><body><nav>Host navigation</nav>{{ template_content }}</body></html>');
    app('view')->addLocation($views);
    config(['aether-email-builder.archive.layout' => 'host_shell']);
    $campaign = archiveCampaign();
    archiveSend($campaign);

    $html = (string) test()->get('/email-archive/'.archiveId($campaign))->assertOk()->getContent();

    expect($html)->toContain('<nav>Host navigation</nav>')
        ->toContain('<link rel="canonical"')
        ->toContain('Saved paragraph for there');
});

it('refuses an archive path that is not a URL path', function (mixed $path): void {
    config(['aether-email-builder.archive.path' => $path]);

    expect(fn (): string => ArchivePages::path())->toThrow(InvalidArgumentException::class, 'must be a URL path');
})->with(['', '../up', 'a b', 5]);
