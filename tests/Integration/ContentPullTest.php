<?php

declare(strict_types=1);

use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Psr\Log\NullLogger;
use Statamic\Auth\File\User as UserObject;
use Statamic\Entries\Entry as EntryObject;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Statamic\Facades\User;
use Statamic\Fields\Field;
use Statamic\Sites\Site as SendingSite;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email;
use UAMSWeb\Aether\EmailBuilder\Actions\SendTestEmail;
use UAMSWeb\Aether\EmailBuilder\Compiler\CampaignCompiler;
use UAMSWeb\Aether\EmailBuilder\Content\ChecksListedContent;
use UAMSWeb\Aether\EmailBuilder\Content\ContentItem;
use UAMSWeb\Aether\EmailBuilder\Content\ContentSelection;
use UAMSWeb\Aether\EmailBuilder\Content\ContentSource;
use UAMSWeb\Aether\EmailBuilder\Content\ContentSources;
use UAMSWeb\Aether\EmailBuilder\Content\EntriesSource;
use UAMSWeb\Aether\EmailBuilder\Dispatch\CampaignDispatcher;
use UAMSWeb\Aether\EmailBuilder\Dispatch\LogDispatcher;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Senders;
use UAMSWeb\Aether\EmailBuilder\Dns\DnsResolver;
use UAMSWeb\Aether\EmailBuilder\Fieldtypes\EmailContent;
use UAMSWeb\Aether\EmailBuilder\Jobs\DispatchCampaignSend;
use UAMSWeb\Aether\EmailBuilder\Preflight\CampaignPreflight;
use UAMSWeb\Aether\EmailBuilder\Sending\CampaignSending;
use UAMSWeb\Aether\EmailBuilder\Sending\SendStore;
use UAMSWeb\Aether\EmailBuilder\Tests\Support\TemporaryPaths;

/**
 * The content sets list what their source finds for the sending site, with absolute addresses
 * carrying the campaign's UTM values, and the compiled email keeps what it listed.
 *
 * @command  vendor/bin/pest tests/Integration/ContentPullTest.php
 */

/**
 * Save a post of a site.
 *
 * @param  string  $slug  Its slug, and its identifier after a prefix.
 * @param  string  $date  Its date, `Y-m-d`.
 * @param  array<string, mixed>  $data  Data over the title.
 */
function pulledPost(string $slug, string $date, string $site = 'default', array $data = [], bool $published = true): string
{
    $entry = Entry::make();
    if (! $entry instanceof EntryObject) {
        throw new RuntimeException('Statamic made no entry.');
    }

    $entry->id('aeb-post-'.$slug);
    $entry->collection('posts');
    $entry->locale($site);
    $entry->slug($slug);
    $entry->date($date);
    $entry->published($published);
    $entry->data(['title' => ucfirst($slug), 'description' => "About {$slug}.", ...$data]);
    $entry->save();

    return 'aeb-post-'.$slug;
}

/**
 * A campaign holding one content set.
 *
 * @param  array<string, mixed>  $values  The set's values.
 * @param  string  $set  The set.
 * @param  string  $site  The sending site.
 */
function pulledCampaign(array $values = [], string $set = 'email_news', string $site = 'default'): EntryObject
{
    $entry = Entry::make();
    if (! $entry instanceof EntryObject) {
        throw new RuntimeException('Statamic made no entry.');
    }

    $entry->id('aeb-pull-'.bin2hex(random_bytes(4)));
    $entry->collection('campaigns');
    $entry->blueprint('newsletter');
    $entry->locale($site);
    $entry->slug('spring');
    $entry->data([
        'title' => 'Spring',
        'email_builder' => [['type' => 'set', 'attrs' => ['id' => 'a', 'values' => ['type' => $set, 'heading' => 'Latest news', 'limit' => 3, ...$values]]]],
    ]);

    return $entry;
}

/**
 * Set up what a send needs: a sender whose domain passes, a published list, and a store and dispatcher of the test's own.
 *
 * @param  string  $directory  The test's own directory.
 */
function pulledSending(string $directory): void
{
    config([
        'aether-email-builder.brand.default.postal_address' => "100 Main Street\nSpringfield, AR 72000",
        'aether-email-builder.sending.senders' => ['news' => ['name' => 'UAMS News', 'email' => 'news@example.org']],
        'aether-email-builder.sending.dkim_selectors' => ['example.org' => ['s1']],
    ]);
    app()->forgetInstance(Senders::class);
    app()->instance(SendStore::class, new SendStore(Storage::build(['driver' => 'local', 'root' => $directory.'/sends'])));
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

    $lists = Collection::make('campaign_lists');
    $lists->sites(['default']);
    $lists->save();

    $list = Entry::make();
    if (! $list instanceof EntryObject) {
        throw new RuntimeException('Statamic made no entry.');
    }

    $list->id('aeb-pull-list');
    $list->collection($lists);
    $list->data(['title' => 'Monthly', 'sendy_list_id' => 'sendy-news']);
    $list->save();
}

/**
 * A saved campaign holding one content set, with its sending fields filled.
 *
 * @param  array<string, mixed>  $values  The set's values.
 * @param  array<string, mixed>  $data  Data over the campaign's.
 * @param  string  $set  The set.
 */
function sendablePull(array $values = [], array $data = [], string $set = 'email_news'): EntryObject
{
    $campaign = pulledCampaign($values, $set);
    $campaign->merge(['subject' => 'News', 'author' => 'aeb-author', 'lists' => ['aeb-pull-list'], 'sender' => 'news', 'tracking' => 'aggregate', ...$data]);
    $campaign->save();

    return $campaign;
}

/**
 * Schedule a campaign holding one content set for tomorrow, and give its send's identifier.
 *
 * @param  array<string, mixed>  $values  The set's values.
 * @param  string  $set  The set.
 */
function scheduledPull(array $values = [], string $set = 'email_news'): string
{
    Queue::fake();
    config(['queue.default' => 'database']);
    $campaign = sendablePull($values, ['send_at' => now()->addDay()->startOfMinute()->toAtomString()], $set);
    app(CampaignSending::class)->approve($campaign, 'aeb-approver');

    return app(CampaignSending::class)->send($campaign, 'aeb-sender');
}

/**
 * Run a send's job once it is due, and give what became of the send.
 *
 * @param  string  $id  The send's identifier.
 * @return array{state: mixed, messages: list<mixed>} Its state, and the message of each content blocker.
 */
function duePull(string $id): array
{
    test()->travel(2)->days();
    new DispatchCampaignSend($id)->handle(app(SendStore::class), new LogDispatcher(new NullLogger), app(CampaignSending::class));
    $outcome = app(SendStore::class)->outcome($id) ?? [];
    $blockers = is_array($outcome['blockers'] ?? null) ? $outcome['blockers'] : [];

    return ['state' => $outcome['state'] ?? null, 'messages' => array_values(collect($blockers)->where('rule', CampaignSending::CONTENT_WITHDRAWN)->pluck('message')->all())];
}

/**
 * A saved post, failing when there is none.
 *
 * @param  string  $id  Its identifier.
 */
function savedPost(string $id): EntryObject
{
    $entry = Entry::find($id);

    return $entry instanceof EntryObject ? $entry : throw new RuntimeException("There is no post '{$id}'.");
}

/**
 * A source that lists one item, and answers for it when a send is due.
 *
 * @param  string  $itemId  The identifier it gives the item.
 * @param  bool|null  $answer  Whether the item may still be listed, or null to fail.
 */
function answeringSource(string $itemId, ?bool $answer): ChecksListedContent
{
    return new readonly class($itemId, $answer) implements ChecksListedContent
    {
        public function __construct(private string $itemId, private ?bool $answer) {}

        public function available(): bool
        {
            return true;
        }

        public function fields(): array
        {
            return [];
        }

        public function select(array $values, SendingSite $site): ContentSelection
        {
            return new ContentSelection([new ContentItem('Health fair', 'https://events.example.org/fair', id: $this->itemId)]);
        }

        public function mayStillList(string $id, SendingSite $site): bool
        {
            return $this->answer ?? throw new RuntimeException('The feed timed out.');
        }
    };
}

uses(PreventsSavingStacheItemsToDisk::class);

beforeEach(function (): void {
    $this->contentDirectory = TemporaryPaths::make('aeb-pull');
    config(['statamic.system.multisite' => true, 'statamic.editions.pro' => true]);
    Site::setSites([
        'default' => ['name' => 'UAMS Health', 'url' => 'http://localhost/', 'locale' => 'en_US'],
        'cardiology' => ['name' => 'Cardiology', 'url' => 'http://localhost/cardiology/', 'locale' => 'en_US'],
    ]);
    $posts = Collection::make('posts');
    $posts->sites(['default', 'cardiology']);
    $posts->routes('news/{slug}');
    $posts->dated(true);
    $posts->save();
    Collection::make('post_categories')->save();
    $campaigns = Collection::make('campaigns');
    $campaigns->sites(['default', 'cardiology']);
    $campaigns->save();
});

it('lists the newest published posts of the sending site, linked absolutely with the campaign’s UTM values', function (): void {
    pulledPost('old', '2026-01-01');
    pulledPost('new', '2026-03-01');
    pulledPost('middle', '2026-02-01');
    pulledPost('draft', '2026-04-01', published: false);
    pulledPost('heart', '2026-05-01', 'cardiology');

    $compiled = app(CampaignCompiler::class)->compile(pulledCampaign(['limit' => 2]));
    $url = 'http://localhost/news/new?utm_source=newsletter&utm_medium=email&utm_campaign=spring';

    expect($compiled->html->html)->toContain('Latest news')->toContain('href="'.e($url).'"')->toContain('About new.')->toContain('March 1, 2026')
        ->toContain('Middle')->not->toContain('Old')->not->toContain('Draft')->not->toContain('Heart')
        ->and($compiled->text)->toContain("Latest news\n\nNew\nMarch 1, 2026\nAbout new.\n".$url);
});

it('lists only the sending site’s posts for a campaign of another site', function (): void {
    pulledPost('main', '2026-03-01');
    pulledPost('heart', '2026-02-01', 'cardiology');

    $html = app(CampaignCompiler::class)->compile(pulledCampaign(site: 'cardiology'))->html->html;

    expect($html)->toContain('http://localhost/cardiology/news/heart?')->not->toContain('Main');
});

it('narrows the newest posts to the chosen categories', function (): void {
    pulledPost('research', '2026-02-01', data: ['post_categories' => ['aeb-cat-research']]);
    pulledPost('clinic', '2026-03-01', data: ['post_categories' => ['aeb-cat-clinic']]);

    $html = app(CampaignCompiler::class)->compile(pulledCampaign(['categories' => ['aeb-cat-research']]))->html->html;

    expect($html)->toContain('Research')->not->toContain('Clinic');
});

it('lists the picks in the order picked, leaving out and warning of what the site has not published', function (): void {
    $first = pulledPost('first', '2026-01-01');
    $second = pulledPost('second', '2026-02-01');
    $draft = pulledPost('draft', '2026-02-01', published: false);
    $other = pulledPost('other', '2026-02-01', 'cardiology');
    $campaign = pulledCampaign(['picks' => [$first, $draft, $other, $second, 'aeb-none']]);

    $compiled = app(CampaignCompiler::class)->compile($campaign);
    $findings = app(CampaignPreflight::class)->check($campaign)->warnings();

    expect((int) strpos($compiled->text, 'First'))->toBeLessThan((int) strpos($compiled->text, 'Second'))
        ->and($compiled->text)->not->toContain('Draft')->not->toContain('Other')
        ->and(collect($findings)->where('rule', 'generic.content')->pluck('message')->all())->toBe(['Block 1 leaves out 3 picked items not published on this site.']);
});

it('writes nothing, and warns, for a set that lists nothing', function (): void {
    $campaign = pulledCampaign();

    $compiled = app(CampaignCompiler::class)->compile($campaign);
    $findings = app(CampaignPreflight::class)->check($campaign)->warnings();

    expect($compiled->html->html)->not->toContain('Latest news')
        ->and($compiled->text)->not->toContain('Latest news')
        ->and(collect($findings)->where('rule', 'generic.content')->count())->toBe(1);
});

it('lists what a host’s source finds, escaped, for events and in place of the default', function (string $set): void {
    app(ContentSources::class)->register($set, new class implements ContentSource
    {
        public function available(): bool
        {
            return true;
        }

        public function fields(): array
        {
            return [['handle' => 'feed', 'field' => ['type' => 'text']]];
        }

        public function select(array $values, SendingSite $site): ContentSelection
        {
            return new ContentSelection([new ContentItem('Walk <b>& talk</b>', 'https://events.example.org/walk', meta: 'May 2 on '.(is_string($handle = $site->handle()) ? $handle : ''))]);
        }
    });

    $compiled = app(CampaignCompiler::class)->compile(pulledCampaign([], $set));

    expect($compiled->html->html)->toContain('Walk &lt;b&gt;&amp; talk&lt;/b&gt;')->toContain('https://events.example.org/walk?utm_source=newsletter')->toContain('May 2 on default');
})->with(['email_events', 'email_news']);

it('refuses to compile a content set that has no source', function (): void {
    expect(fn () => app(CampaignCompiler::class)->compile(pulledCampaign([], 'email_events')))
        ->toThrow(InvalidArgumentException::class, 'has no content source');
});

it('offers a content set in the editor only when it has a source, with the source’s fields', function (): void {
    $field = new Field('email_builder', ['type' => 'aether_email_content']);
    $fieldtype = new EmailContent;
    $fieldtype->setField($field);

    $sets = [];
    $groups = $fieldtype->config('sets');
    foreach (is_array($groups) ? $groups : [] as $group) {
        $sets += is_array($group) && is_array($group['sets'] ?? null) ? $group['sets'] : [];
    }

    $news = is_array($sets['email_news'] ?? null) && is_array($sets['email_news']['fields'] ?? null) ? $sets['email_news']['fields'] : [];

    // Posts exist, people do not, and events has no default source
    expect(array_keys($sets))->toContain('email_news')->not->toContain('email_people')->not->toContain('email_events')
        ->and(array_column($news, 'handle'))->toBe(['picks', 'categories', 'heading', 'limit']);
});

it('keeps what it pulled in the sent copy and the archive page, whatever the post says later', function (): void {
    pulledSending($this->contentDirectory);

    $post = pulledPost('original', '2026-03-01');
    $campaign = sendablePull();

    $sending = app(CampaignSending::class);
    $sending->approve($campaign, 'aeb-approver');

    $send = $sending->send($campaign, 'aeb-sender');
    $entry = Entry::find($post);
    if (! $entry instanceof EntryObject) {
        throw new RuntimeException('There is no post.');
    }

    $entry->set('title', 'Rewritten');
    $entry->save();

    expect(app(SendStore::class)->record($send)?->message->html->html)->toContain('Original')->not->toContain('Rewritten');
    expect((string) test()->get('/email-archive/'.(is_string($id = $campaign->id()) ? $id : ''))->assertOk()->getContent())->toContain('Original')->not->toContain('Rewritten');
});

it('keeps out of the newest what the collection keeps out of listings', function (): void {
    $posts = Collection::findByHandle('posts') ?? throw new RuntimeException('There is no collection.');
    $posts->futureDateBehavior('unlisted');
    $posts->save();
    pulledPost('shown', '2026-01-01');
    pulledPost('embargoed', '2099-01-01');
    pulledPost('moved', '2026-02-01', data: ['redirect' => 'mailto:news@example.org']);

    $html = app(CampaignCompiler::class)->compile(pulledCampaign())->html->html;

    expect($html)->toContain('Shown')->not->toContain('Embargoed')->not->toContain('Moved');
});

it('leaves out a pick that redirects to an address an email cannot link to', function (): void {
    $moved = pulledPost('moved', '2026-02-01', data: ['redirect' => 'mailto:news@example.org']);

    $compiled = app(CampaignCompiler::class)->compile(pulledCampaign(['picks' => [$moved]]));

    expect($compiled->text)->not->toContain('Moved');
});

it('matches a category saved as one value', function (): void {
    pulledPost('single', '2026-01-01', data: ['post_categories' => 'aeb-research']);
    pulledPost('other', '2026-02-01', data: ['post_categories' => 'aeb-clinic']);

    $text = app(CampaignCompiler::class)->compile(pulledCampaign(['categories' => ['aeb-research']]))->text;

    expect($text)->toContain('Single')->not->toContain('Other');
});

it('writes a summary as the reader should see it', function (): void {
    pulledPost('pressure', '2026-01-01', data: ['description' => '<p>Target BP <140/90</p><p>Heart&nbsp;care &amp; more</p>']);

    $text = app(CampaignCompiler::class)->compile(pulledCampaign())->text;

    expect($text)->toContain('Target BP <140/90 Heart care & more');
});

it('dates a timed post in the display timezone', function (): void {
    config(['statamic.system.display_timezone' => 'America/Chicago']);
    $blueprint = Blueprint::make('post');
    $blueprint->setNamespace('collections.posts');
    $blueprint->setContents(['fields' => [['handle' => 'date', 'field' => ['type' => 'date', 'time_enabled' => true]]]]);
    $blueprint->save();
    pulledPost('evening', '2026-03-02-0100');

    $text = app(CampaignCompiler::class)->compile(pulledCampaign())->text;

    expect($text)->toContain('March 1, 2026');
});

it('turns a failing source into a preflight blocker', function (): void {
    app(ContentSources::class)->register('email_events', new class implements ContentSource
    {
        public function available(): bool
        {
            return true;
        }

        public function fields(): array
        {
            return [];
        }

        public function select(array $values, SendingSite $site): ContentSelection
        {
            throw new RuntimeException('The feed timed out.');
        }
    });

    $blockers = app(CampaignPreflight::class)->check(pulledCampaign(set: 'email_events'))->blockers();

    expect(implode(' ', array_column($blockers, 'message')))->toContain("could not be read from the source of 'email_events'");
});

it('counts a content set’s headings in the heading order', function (?string $heading): void {
    pulledPost('one', '2026-01-01');
    $campaign = pulledCampaign();
    $campaign->set('email_builder', [
        ['type' => 'set', 'attrs' => ['id' => 'h', 'values' => ['type' => 'email_heading', 'level' => 'h1', 'text' => 'Top']]],
        ['type' => 'set', 'attrs' => ['id' => 'a', 'values' => ['type' => 'email_news', 'heading' => $heading]]],
        ['type' => 'set', 'attrs' => ['id' => 'd', 'values' => ['type' => 'email_heading', 'level' => 'h3', 'text' => 'Deep']]],
    ]);

    $findings = collect(app(CampaignPreflight::class)->check($campaign)->warnings())->where('rule', 'generic.heading_order');

    // Without the set's own headings, the level 3 after the level 1 would skip a level
    expect($findings->count())->toBe(0);
})->with([
    'headed' => ['Latest news'],
    'with no heading' => [null],
]);

it('mails a test carrying what the news, people and events sets list, with the dark-mode styles', function (): void {
    config(['mail.default' => 'array']);
    foreach (['email_news' => 'Clinic opens', 'email_people' => 'Dr. Rivera', 'email_events' => 'Health fair'] as $set => $title) {
        app(ContentSources::class)->register($set, new readonly class($title) implements ContentSource
        {
            public function __construct(private string $title) {}

            public function available(): bool
            {
                return true;
            }

            public function fields(): array
            {
                return [];
            }

            public function select(array $values, SendingSite $site): ContentSelection
            {
                return new ContentSelection([new ContentItem($this->title, 'https://example.org/item', 'About '.$this->title.'.')]);
            }
        });
    }

    $campaign = pulledCampaign();
    $campaign->data([
        'title' => 'Spring',
        'subject' => 'Spring news',
        'email_builder' => array_map(
            fn (string $set): array => ['type' => 'set', 'attrs' => ['id' => $set, 'values' => ['type' => $set, 'heading' => "Heading of {$set}", 'limit' => 3]]],
            ContentSources::SETS,
        ),
    ]);
    $user = User::make();
    if (! $user instanceof UserObject) {
        throw new RuntimeException('Statamic made no user.');
    }

    $user->id('aeb-sets-sender');
    $user->makeSuper();

    test()->actingAs($user);

    (new SendTestEmail)->run(collect([$campaign]), ['recipients' => 'reader@example.test']);

    $transport = Mail::mailer('array')->getSymfonyTransport();
    if (! $transport instanceof ArrayTransport) {
        throw new RuntimeException('The array mailer is not configured.');
    }

    $sent = $transport->messages()->first();
    $email = $sent instanceof SentMessage ? $sent->getOriginalMessage() : null;
    if (! $email instanceof Email) {
        throw new RuntimeException('No email was sent.');
    }

    foreach (['Heading of email_news', 'Clinic opens', 'Heading of email_people', 'Dr. Rivera', 'Heading of email_events', 'Health fair'] as $shown) {
        expect((string) $email->getHtmlBody())->toContain($shown)
            ->and((string) $email->getTextBody())->toContain($shown);
    }

    expect((string) $email->getHtmlBody())
        ->toContain('<meta name="color-scheme" content="light dark">')
        ->toContain('@media (prefers-color-scheme: dark)');
});

it('does not dispatch a due send that lists a post no longer public, picked or among the newest', function (bool $picked, string $change): void {
    pulledSending($this->contentDirectory);
    $kept = pulledPost('kept', '2026-01-01');
    $gone = pulledPost('gone', '2026-02-01');
    $id = scheduledPull($picked ? ['picks' => [$kept, $gone]] : []);
    $post = savedPost($gone);
    if ($change === 'deleted') {
        $post->delete();
    } else {
        $post->published(false);
        $post->save();
    }

    expect(duePull($id))->toBe(['state' => 'blocked', 'messages' => ["Block 1 lists 'Gone', which is no longer public."]]);
})->with(['picked' => true, 'newest' => false])->with(['unpublished', 'deleted']);

it('dispatches a due send as it was frozen while everything it lists is public, whatever is newer or edited', function (bool $picked): void {
    pulledSending($this->contentDirectory);
    $post = pulledPost('original', '2026-01-01');
    $id = scheduledPull($picked ? ['picks' => [$post]] : ['limit' => 1]);
    pulledPost('newer', '2026-02-01');
    $entry = savedPost($post);
    $entry->set('title', 'Rewritten');
    $entry->save();

    expect(duePull($id))->toBe(['state' => 'sent', 'messages' => []])
        ->and(app(SendStore::class)->record($id)?->message->html->html)->toContain('Original')->not->toContain('Rewritten')->not->toContain('Newer');
})->with(['picked' => true, 'newest' => false]);

it('asks a host’s source about the items it gave an identifier, and stops a due send it cannot answer for', function (string $itemId, ?bool $answer, string $state, array $messages): void {
    /** @var list<string> $messages */
    pulledSending($this->contentDirectory);
    app(ContentSources::class)->register('email_events', answeringSource($itemId, $answer));

    expect(duePull(scheduledPull(set: 'email_events')))->toBe(['state' => $state, 'messages' => $messages]);
})->with([
    'still public' => ['fair-1', true, 'sent', []],
    'withdrawn' => ['fair-1', false, 'blocked', ["Block 1 lists 'Health fair', which is no longer public."]],
    'failing' => ['fair-1', null, 'blocked', ["What block 1 lists could not be checked with the source of 'email_events'."]],
    'no identifier' => ['', false, 'sent', []],
]);

it('sends a due send whose source answers nothing about its items, and stops one whose source is gone', function (bool $removed): void {
    pulledSending($this->contentDirectory);
    $source = new class implements ContentSource
    {
        public bool $usable = true;

        public function available(): bool
        {
            return $this->usable;
        }

        public function fields(): array
        {
            return [];
        }

        public function select(array $values, SendingSite $site): ContentSelection
        {
            return new ContentSelection([new ContentItem('Health fair', 'https://events.example.org/fair', id: 'fair-1')]);
        }
    };
    app(ContentSources::class)->register('email_events', $source);

    $id = scheduledPull(set: 'email_events');
    $source->usable = ! $removed;

    expect(duePull($id))->toBe($removed
        ? ['state' => 'blocked', 'messages' => ["What block 1 lists could not be checked with the source of 'email_events'."]]
        : ['state' => 'sent', 'messages' => []]);
})->with(['kept' => false, 'removed' => true]);

it('keeps the identifier of an entry whose driver numbers them, so it can be asked about later', function (): void {
    $entry = Entry::make();
    if (! $entry instanceof EntryObject) {
        throw new RuntimeException('Statamic made no entry.');
    }

    $entry->id(7);
    $entry->collection('posts');
    $entry->locale('default');
    $entry->slug('numbered');
    $entry->date('2026-01-01');
    $entry->data(['title' => 'Numbered']);
    Entry::partialMock()->shouldReceive('find')->with('7')->andReturn($entry);
    $site = Site::get('default');
    if (! $site instanceof SendingSite) {
        throw new RuntimeException('There is no site.');
    }

    $items = new EntriesSource('posts')->select(['picks' => ['7']], $site)->items;

    expect(array_map(static fn (ContentItem $item): string => $item->id, $items))->toBe(['7']);
});
