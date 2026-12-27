<?php

declare(strict_types=1);

use Illuminate\Contracts\Bus\Dispatcher as Bus;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Psr\Log\NullLogger;
use Statamic\Auth\File\User as UserObject;
use Statamic\Auth\PermissionCache;
use Statamic\Contracts\Entries\EntryRepository;
use Statamic\Entries\Collection as CollectionObject;
use Statamic\Entries\Entry as EntryObject;
use Statamic\Events\EntrySaved;
use Statamic\Facades\Blink;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Permission;
use Statamic\Facades\Site;
use Statamic\Facades\User;
use Statamic\Fields\Fields;
use UAMSWeb\Aether\EmailBuilder\Actions\ApproveCampaign;
use UAMSWeb\Aether\EmailBuilder\Actions\CancelScheduledSend;
use UAMSWeb\Aether\EmailBuilder\Actions\RejectCampaign;
use UAMSWeb\Aether\EmailBuilder\Actions\SendCampaign;
use UAMSWeb\Aether\EmailBuilder\Actions\SetCampaignRecipients;
use UAMSWeb\Aether\EmailBuilder\Compiler\CampaignCompiler;
use UAMSWeb\Aether\EmailBuilder\Dispatch\CampaignDispatcher;
use UAMSWeb\Aether\EmailBuilder\Dispatch\DispatchFailed;
use UAMSWeb\Aether\EmailBuilder\Dispatch\DispatchResult;
use UAMSWeb\Aether\EmailBuilder\Dispatch\LogDispatcher;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Recipient;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Sender;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Senders;
use UAMSWeb\Aether\EmailBuilder\Dispatch\SendRecord;
use UAMSWeb\Aether\EmailBuilder\Dns\DnsResolver;
use UAMSWeb\Aether\EmailBuilder\Jobs\DispatchCampaignSend;
use UAMSWeb\Aether\EmailBuilder\Lists\CampaignList;
use UAMSWeb\Aether\EmailBuilder\Mail\StoppedSendMail;
use UAMSWeb\Aether\EmailBuilder\Mail\UncertainSendMail;
use UAMSWeb\Aether\EmailBuilder\Preflight\Finding;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightCampaign;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRule;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRules;
use UAMSWeb\Aether\EmailBuilder\Sending\ApprovalStatus;
use UAMSWeb\Aether\EmailBuilder\Sending\CampaignSending;
use UAMSWeb\Aether\EmailBuilder\Sending\SendRefused;
use UAMSWeb\Aether\EmailBuilder\Sending\SendStore;
use UAMSWeb\Aether\EmailBuilder\ServiceProvider;

/**
 * A campaign is approved by someone who did not write it, as it stands, and sending it freezes
 * the approved message onto a send record that a queued job hands to the dispatcher once.
 *
 * @command  vendor/bin/pest tests/Integration/CampaignSendingTest.php
 */

/**
 * A disk of its own for one test, so parallel workers never share a send.
 */
function sendingDisk(): Filesystem
{
    return Storage::build(['driver' => 'local', 'root' => sys_get_temp_dir().'/aeb-sends-'.uniqid('', true)]);
}

/**
 * A published list registry entry of the default site, which `Entry::find()` returns.
 *
 * @param  string  $id  The entry's identifier.
 * @param  string  $sendyId  The list's Sendy identifier.
 */
function sendingList(string $id, string $sendyId = 'sendy-news'): EntryObject
{
    $lists = Collection::make('campaign_lists');
    Blink::put('collection-campaign_lists', $lists);
    $entry = Entry::make();
    if (! $entry instanceof EntryObject) {
        throw new RuntimeException('Statamic made no entry.');
    }

    $entry->id($id);
    $entry->collection($lists);
    $entry->data(['title' => 'Monthly news', 'sendy_list_id' => $sendyId]);
    Entry::partialMock()->shouldReceive('find')->with($id)->andReturn($entry);

    return $entry;
}

/**
 * A campaign ready to approve and send, written by `aeb-author`, built in memory and never saved.
 *
 * @param  array<string, mixed>  $data  Data to set over the ready campaign's.
 */
function sendingCampaign(array $data = []): EntryObject
{
    $campaigns = Collection::make('campaigns');
    Blink::put('collection-campaigns', $campaigns);
    $entry = Entry::make();
    if (! $entry instanceof EntryObject) {
        throw new RuntimeException('Statamic made no entry.');
    }

    sendingList('aeb-list-news');
    $entry->id('aeb-campaign-'.bin2hex(random_bytes(4)));
    $entry->collection($campaigns);
    $entry->blueprint('newsletter');
    $entry->data([
        'title' => 'Spring',
        'subject' => 'Spring news',
        'preheader' => 'Clinic hours',
        'email_builder' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Saved paragraph']]]],
        'author' => 'aeb-author',
        'lists' => ['aeb-list-news'],
        'sender' => 'news',
        'tracking' => 'aggregate',
        ...$data,
    ]);
    Entry::partialMock()->shouldReceive('find')->with($entry->id())->andReturn($entry);

    return $entry;
}

/**
 * The sending service, over a store of its own.
 */
function sending(): CampaignSending
{
    return app(CampaignSending::class);
}

/**
 * The refusal a call throws, failing when it throws none.
 *
 * @param  Closure(): mixed  $call  The call.
 */
function sendRefusal(Closure $call): SendRefused
{
    try {
        $call();
    } catch (SendRefused $sendRefused) {
        return $sendRefused;
    }

    throw new RuntimeException('Nothing was refused.');
}

/**
 * The frozen send a store holds, failing when it holds none.
 *
 * @param  string  $id  The send's identifier.
 */
function frozenSend(string $id): SendRecord
{
    return app(SendStore::class)->record($id) ?? throw new RuntimeException("There is no frozen send '{$id}'.");
}

/**
 * A campaign's identifier.
 *
 * @param  EntryObject  $campaign  The campaign.
 */
function campaignKey(EntryObject $campaign): string
{
    $id = $campaign->id();

    return is_string($id) ? $id : throw new RuntimeException('The campaign has no identifier.');
}

/**
 * A user built in memory and never saved, holding only the given permissions.
 *
 * @param  string  $id  The user's id.
 * @param  list<string>  $permissions  The permissions, as a role would grant them.
 */
function sendingUser(string $id, array $permissions): UserObject
{
    $user = User::make();
    if (! $user instanceof UserObject) {
        throw new RuntimeException('Statamic made no user.');
    }

    $user->id($id);
    $user->email("{$id}@example.test");

    app(PermissionCache::class)->put($id, collect($permissions));

    return $user;
}

beforeEach(function (): void {
    config([
        'aether-email-builder.brand.default.postal_address' => "100 Main Street\nSpringfield, AR 72000",
        'aether-email-builder.sending.senders' => ['news' => ['name' => 'UAMS News', 'email' => 'news@example.org']],
    ]);
    app()->forgetInstance(Senders::class);
    app()->instance(SendStore::class, new SendStore(sendingDisk()));

    // Let the sender's domain pass the sender authentication rule without DNS
    config(['aether-email-builder.sending.dkim_selectors' => ['example.org' => ['s1']]]);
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

it('lets someone other than its author approve a campaign as it stands', function (): void {
    $campaign = sendingCampaign();

    expect(sending()->status($campaign))->toBe(ApprovalStatus::Pending);
    sending()->approve($campaign, 'aeb-approver');

    expect(sending()->status($campaign))->toBe(ApprovalStatus::Approved)
        ->and(app(SendStore::class)->approval(campaignKey($campaign))?->userId)->toBe('aeb-approver');
});

it('refuses an approval by the campaign’s author, its last editor or anyone who saved it before', function (string $user): void {
    $campaign = sendingCampaign(['updated_by' => 'aeb-editor']);
    app(SendStore::class)->addContributor(campaignKey($campaign), 'aeb-writer');

    expect(sendRefusal(fn () => sending()->approve($campaign, $user))->reasons)->toBe(['You wrote or edited this campaign, so someone else must review it.'])
        ->and(sending()->status($campaign))->toBe(ApprovalStatus::Pending);
})->with(['author' => 'aeb-author', 'last editor' => 'aeb-editor', 'earlier saver' => 'aeb-writer']);

it('records each user who saves a campaign, and only for a campaign', function (): void {
    $campaign = sendingCampaign();
    test()->actingAs(sendingUser('aeb-writer', []));
    ServiceProvider::recordContributor($campaign);
    ServiceProvider::recordContributor($campaign);
    test()->actingAs(sendingUser('aeb-colleague', []));
    ServiceProvider::recordContributor($campaign);
    ServiceProvider::recordContributor(sendingList('aeb-list-y'));

    expect(app(SendStore::class)->contributors(campaignKey($campaign)))->toBe(['aeb-writer', 'aeb-colleague'])
        ->and(app(SendStore::class)->contributors('aeb-list-y'))->toBe([])
        ->and(sendRefusal(fn () => sending()->approve($campaign, 'aeb-writer'))->reasons)->toBe(['You wrote or edited this campaign, so someone else must review it.']);
});

it('records a campaign saved through the entry repository, by its last editor when nobody is signed in', function (): void {
    $campaign = sendingCampaign(['updated_by' => 42]);
    EntrySaved::dispatch($campaign);

    expect(app(SendStore::class)->contributors(campaignKey($campaign)))->toBe(['42'])
        ->and(sendRefusal(fn () => sending()->approve($campaign, '42'))->reasons)->toBe(['You wrote or edited this campaign, so someone else must review it.']);
});

it('refuses a rejection by someone who wrote or edited the campaign', function (): void {
    $campaign = sendingCampaign();
    sending()->approve($campaign, 'aeb-approver');

    expect(sendRefusal(fn () => sending()->reject($campaign, 'aeb-author', 'No.'))->reasons)->toBe(['You wrote or edited this campaign, so someone else must review it.'])
        ->and(sending()->status($campaign))->toBe(ApprovalStatus::Approved);
});

it('voids an approval when what a send would freeze changes outside the campaign', function (Closure $change): void {
    $campaign = sendingCampaign();
    sending()->approve($campaign, 'aeb-approver');

    $change();

    expect(sending()->status($campaign))->toBe(ApprovalStatus::Pending)
        ->and(sending()->sendRefusals($campaign))->toContain('The campaign changed after it was approved, so it needs approving again.');
})->with([
    'the list’s Sendy ID' => [function (): void {
        $list = Entry::find('aeb-list-news');
        if ($list instanceof EntryObject) {
            $list->set('sendy_list_id', 'all-patients');
        }
    }],
    'the sender’s address' => [function (): void {
        config(['aether-email-builder.sending.senders' => ['news' => ['name' => 'UAMS News', 'email' => 'other@example.org']]]);
        app()->forgetInstance(Senders::class);
    }],
    'the postal address' => [fn () => config(['aether-email-builder.brand.default.postal_address' => "200 Other Street\nSpringfield, AR 72000"])],
]);

it('refuses an approval while the sending fields are incomplete', function (): void {
    expect(sendRefusal(fn () => sending()->approve(sendingCampaign(['sender' => null]), 'aeb-approver'))->reasons)->toBe(['Pick an approved sender.']);
});

it('refuses to approve or send a campaign with a preflight blocker, naming its rule and authority, and clears once it is fixed', function (): void {
    config(['aether-email-builder.brand.default.postal_address' => '']);
    $campaign = sendingCampaign();

    $approval = sendRefusal(fn () => sending()->approve($campaign, 'aeb-approver'));
    expect(implode(' ', $approval->reasons))->toContain('(generic.postal_address; CAN-SPAM Act, 15 U.S.C. 7704(a)(5)(A)(iii): a commercial email carries a valid physical postal address of the sender)')
        ->and(implode(' ', sending()->sendRefusals($campaign)))->toContain(...sending()->blockers($campaign));

    config(['aether-email-builder.brand.default.postal_address' => "100 Main Street\nSpringfield, AR 72000"]);
    expect(sending()->blockers($campaign))->toBe([]);
    sending()->approve($campaign, 'aeb-approver');
    expect(sending()->sendRefusals($campaign))->toBe([]);
});

it('voids an approval when the campaign changes afterward', function (string $field, mixed $value): void {
    $campaign = sendingCampaign();
    sendingList('aeb-list-other', 'sendy-other');
    sending()->approve($campaign, 'aeb-approver');

    $campaign->set($field, $value);

    expect(sending()->status($campaign))->toBe(ApprovalStatus::Pending)
        ->and(sending()->sendRefusals($campaign))->toContain('The campaign changed after it was approved, so it needs approving again.')
        ->and(fn (): string => sending()->send($campaign, 'aeb-sender'))->toThrow(SendRefused::class);
})->with([
    'content' => ['subject', 'Summer news'],
    'lists' => ['lists', ['aeb-list-news', 'aeb-list-other']],
    'send time' => ['send_at', '2099-01-01 09:05'],
    'tracking' => ['tracking', 'per_recipient'],
]);

it('refuses to send a campaign that is not approved, or was rejected', function (): void {
    $campaign = sendingCampaign();
    expect(sending()->sendRefusals($campaign))->toBe(['The campaign is not approved.']);

    sending()->reject($campaign, 'aeb-approver', 'Name the clinic.');
    expect(sending()->status($campaign))->toBe(ApprovalStatus::Rejected)
        ->and(app(SendStore::class)->approval(campaignKey($campaign))?->reason)->toBe('Name the clinic.')
        ->and(sending()->sendRefusals($campaign))->toBe(['The campaign is not approved.']);
});

it('refuses a rejection with no reason', function (): void {
    expect(fn () => sending()->reject(sendingCampaign(), 'aeb-approver', '  '))->toThrow(InvalidArgumentException::class, 'Say why the campaign is rejected.');
});

it('refuses to send a campaign whose sending fields are incomplete, naming each', function (array $data, string $reason): void {
    /** @var array<string, mixed> $data */
    $campaign = sendingCampaign($data);
    sendingList('aeb-list-blank', '');

    expect(sending()->sendRefusals($campaign))->toContain($reason);
})->with([
    'no lists' => [['lists' => []], 'Pick at least one list to send to.'],
    'unknown list' => [['lists' => ['aeb-missing']], 'A list the campaign names, aeb-missing, is not a published list in the registry.'],
    'list with no Sendy ID' => [['lists' => ['aeb-list-blank']], 'The list Monthly news has no Sendy list ID.'],
    'no sender' => [['sender' => null], 'Pick an approved sender.'],
    'unapproved sender' => [['sender' => 'other'], 'Pick an approved sender.'],
    'past send time' => [['send_at' => '2000-01-01 09:05'], 'The send time has passed; pick a later one, or clear it to send now.'],
    'unreadable send time' => [['send_at' => 'next blue moon'], 'The send time cannot be read; pick it again, or clear it to send now.'],
    'per-recipient tracking with no reason' => [['tracking' => 'per_recipient', 'tracking_justification' => '  '], 'Per-recipient tracking needs a recorded reason; give one, or choose aggregate-only tracking.'],
]);

it('sends per-recipient tracking once its reason is recorded, and aggregate-only tracking with none', function (array $data): void {
    /** @var array<string, mixed> $data */
    expect(sending()->sendRefusals(sendingCampaign($data)))->not->toContain('Per-recipient tracking needs a recorded reason; give one, or choose aggregate-only tracking.');
})->with([
    'per-recipient with a reason' => [['tracking' => 'per_recipient', 'tracking_justification' => 'Measures the reminder study.']],
    'aggregate' => [['tracking' => 'aggregate']],
    'not set' => [['tracking' => null]],
]);

it('refuses a list that belongs to another site than the campaign', function (): void {
    sendingList('aeb-list-away')->locale('elsewhere');
    $campaign = sendingCampaign(['lists' => ['aeb-list-away']]);

    expect(sending()->sendRefusals($campaign))->toContain("The list Monthly news belongs to another site than the campaign's.");
});

it('freezes the approved message on send, so a later edit does not change what goes out', function (): void {
    Queue::fake();
    config(['queue.default' => 'database']);
    $campaign = sendingCampaign(['send_at' => '2099-01-01 09:05']);
    sending()->approve($campaign, 'aeb-approver');

    $id = sending()->send($campaign, 'aeb-sender');
    $campaign->set('subject', 'Edited after sending');
    $campaign->set('email_builder', [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Edited paragraph']]]]);

    $record = frozenSend($id);
    expect($record->message->subject)->toBe('Spring news')
        ->and($record->message->html->html)->toContain('Saved paragraph')->not->toContain('Edited paragraph')
        ->and($record->message->text)->toContain('Saved paragraph')
        ->and($record->listIds)->toBe(['sendy-news'])
        ->and($record->sender->email)->toBe('news@example.org')
        ->and($record->sendAt?->format(DATE_ATOM))->toBe('2099-01-01T09:05:00+00:00')
        ->and($record->title)->toBe('Spring')
        ->and(app(SendStore::class)->outcome($id))->toBe(['state' => 'frozen']);
    Queue::assertPushed(DispatchCampaignSend::class, fn (DispatchCampaignSend $job): bool => $job->sendId === $id);
});

it('uses the approval up, so a second send needs a second approval', function (): void {
    Queue::fake();
    $campaign = sendingCampaign();
    sending()->approve($campaign, 'aeb-approver');
    sending()->send($campaign, 'aeb-sender');

    expect(sending()->status($campaign))->toBe(ApprovalStatus::Sent)
        ->and(sendRefusal(fn (): string => sending()->send($campaign, 'aeb-sender'))->reasons)->toBe(['The campaign is not approved.']);
    Queue::assertPushed(DispatchCampaignSend::class, 1);
});

it('dispatches a frozen send once and records the service’s answer', function (): void {
    $dispatcher = new LogDispatcher(new NullLogger);
    app()->instance(CampaignDispatcher::class, $dispatcher);
    $campaign = sendingCampaign();
    sending()->approve($campaign, 'aeb-approver');

    $id = sending()->send($campaign, 'aeb-sender');
    new DispatchCampaignSend($id)->handle(app(SendStore::class), $dispatcher, sending());

    expect(array_map(fn (SendRecord $record): string => $record->id, $dispatcher->dispatched()))->toBe([$id])
        ->and(app(SendStore::class)->outcome($id))->toMatchArray(['state' => 'sent', 'service' => 'Log', 'reference' => "log:{$id}", 'rejected' => 0]);
});

it('records a refusal or an uncertain answer, and never dispatches a send that already has an outcome', function (bool $uncertain, string $state): void {
    Queue::fake();
    $campaign = sendingCampaign();
    sending()->approve($campaign, 'aeb-approver');
    $id = sending()->send($campaign, 'aeb-sender');
    $failing = new class($uncertain) implements CampaignDispatcher
    {
        public int $calls = 0;

        public function __construct(private readonly bool $uncertain) {}

        public function service(): string
        {
            return 'test';
        }

        public function dispatch(SendRecord $record): DispatchResult
        {
            $this->calls++;

            throw $this->uncertain ? DispatchFailed::uncertain('test', $record->id, 'timed out') : DispatchFailed::refused('test', $record->id, 'Invalid API key');
        }
    };

    new DispatchCampaignSend($id)->handle(app(SendStore::class), $failing, sending());
    new DispatchCampaignSend($id)->handle(app(SendStore::class), $failing, sending());

    expect($failing->calls)->toBe(1)
        ->and(app(SendStore::class)->outcome($id))->toMatchArray(['state' => $state, 'service' => 'test']);
})->with(['refused' => [false, 'refused'], 'uncertain' => [true, 'uncertain']]);

it('leaves a send marked as possibly sent when its run dies before the answer', function (): void {
    Queue::fake();
    $campaign = sendingCampaign();
    sending()->approve($campaign, 'aeb-approver');
    $id = sending()->send($campaign, 'aeb-sender');
    $dying = new class implements CampaignDispatcher
    {
        public function service(): string
        {
            return 'test';
        }

        public function dispatch(SendRecord $record): DispatchResult
        {
            throw new LogicException('The worker died.');
        }
    };

    expect(fn () => new DispatchCampaignSend($id)->handle(app(SendStore::class), $dying, sending()))->toThrow(LogicException::class)
        ->and(app(SendStore::class)->outcome($id)['state'] ?? null)->toBe('dispatching');
});

it('stores no subscriber address once a send is dispatched: a list send never holds one, and a one-off keeps only their count and hash', function (bool $oneOff): void {
    $disk = sendingDisk();
    app()->instance(SendStore::class, new SendStore($disk));
    $campaign = sendingCampaign($oneOff ? ['audience' => 'addresses', 'lists' => []] : []);
    if ($oneOff) {
        sending()->setRecipients($campaign, "Pat Doe <pat@example.org>\nlee@example.org", 'aeb-author');
    }

    sending()->approve($campaign, 'aeb-approver');
    $id = sending()->send($campaign, 'aeb-sender');

    $addresses = [];
    foreach ($disk->allFiles() as $file) {
        preg_match_all('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', (string) $disk->get($file), $found);
        $addresses = [...$addresses, ...$found[0]];
    }

    $stored = json_decode((string) $disk->get("aether-email-builder/sends/{$id}.json"), true);
    expect(app(SendStore::class)->outcome($id))->toMatchArray(['state' => 'sent'])
        ->and(array_values(array_unique($addresses)))->toBe(['news@example.org'])
        ->and($disk->files('aether-email-builder/recipients'))->toBe([])
        ->and(is_array($stored) ? $stored['recipients'] : null)->toBe($oneOff ? ['count' => 2, 'hash' => Recipient::hash([new Recipient('pat@example.org', 'Pat Doe'), new Recipient('lee@example.org')])] : []);
})->with(['list send' => [false], 'one-off' => [true]]);

it('keeps a one-off campaign’s pasted addresses in the send store, never on the campaign, and counts the paster as an editor', function (): void {
    $campaign = sendingCampaign(['audience' => 'addresses', 'lists' => []]);

    expect(sending()->setRecipients($campaign, "Pat Doe <pat@example.org>\nlee@example.org, PAT@example.org", 'aeb-paster'))->toBe(2)
        ->and(array_map(static fn (Recipient $recipient): string => $recipient->email, sending()->recipients($campaign)))->toBe(['pat@example.org', 'lee@example.org'])
        ->and((string) json_encode($campaign->data()))->not->toContain('example.org')
        ->and(app(SendStore::class)->contributors(campaignKey($campaign)))->toBe(['aeb-paster'])
        ->and(fn (): int => sending()->setRecipients($campaign, 'nope', 'aeb-paster'))->toThrow(InvalidArgumentException::class, 'These are not email addresses: nope.')
        ->and(sending()->recipients($campaign))->toHaveCount(2)
        ->and(sending()->setRecipients($campaign, "  \n", 'aeb-paster'))->toBe(0)
        ->and(sending()->recipients($campaign))->toBe([]);
});

it('refuses a one-off campaign with no pasted addresses, or one that still names lists', function (): void {
    $campaign = sendingCampaign(['audience' => 'addresses']);

    expect(sendRefusal(fn () => sending()->approve($campaign, 'aeb-approver'))->reasons)->toBe([
        'A campaign sent to pasted addresses names no lists; clear the lists, or send it to lists.',
        'Paste the addresses to send to.',
    ]);
});

it('voids the approval of a one-off campaign when its pasted addresses change', function (): void {
    $campaign = sendingCampaign(['audience' => 'addresses', 'lists' => []]);
    sending()->setRecipients($campaign, 'pat@example.org', 'aeb-author');
    sending()->approve($campaign, 'aeb-approver');

    $approved = sending()->status($campaign);

    sending()->setRecipients($campaign, "pat@example.org\nlee@example.org", 'aeb-author');

    expect([$approved, sending()->status($campaign)])->toBe([ApprovalStatus::Approved, ApprovalStatus::Pending])
        ->and(sendRefusal(fn (): string => sending()->send($campaign, 'aeb-sender'))->reasons)->toBe(['The campaign changed after it was approved, so it needs approving again.']);
});

it('freezes a one-off send with its recipients and site, and holds any scheduled send in the queue until its time', function (string $audience, ?string $sendAt, ?string $delay): void {
    Queue::fake();
    config(['queue.default' => 'database']);
    $campaign = sendingCampaign($audience === 'addresses' ? ['audience' => 'addresses', 'lists' => [], 'send_at' => $sendAt] : ['send_at' => $sendAt]);
    sending()->setRecipients($campaign, 'Pat Doe <pat@example.org>', 'aeb-author');
    sending()->approve($campaign, 'aeb-approver');

    $id = sending()->send($campaign, 'aeb-sender');
    $record = frozenSend($id);

    expect([$record->isOneOff(), $record->site, array_map(static fn (Recipient $recipient): array => [$recipient->email, $recipient->name], $record->recipients)])
        ->toBe($audience === 'addresses' ? [true, 'default', [['pat@example.org', 'Pat Doe']]] : [false, 'default', []]);
    Queue::assertPushed(DispatchCampaignSend::class, fn (DispatchCampaignSend $job): bool => $job->sendId === $id
        && ($job->delay instanceof DateTimeInterface ? $job->delay->format(DATE_ATOM) : $job->delay) === $delay);
})->with([
    'one-off now' => ['addresses', null, null],
    'one-off scheduled' => ['addresses', '2099-01-01T09:07:00+00:00', '2099-01-01T09:07:00+00:00'],
    'list send now' => ['lists', null, null],
    'list send scheduled' => ['lists', '2099-01-01T09:05:00+00:00', '2099-01-01T09:05:00+00:00'],
]);

it('refuses a scheduled send on a queue that cannot hold it until its time', function (string $connection, string $sendAt, bool $refused, string $audience): void {
    config([
        'queue.default' => $connection,
        'queue.connections.aeb-sqs' => ['driver' => 'sqs'],
        'queue.connections.aeb-fifo' => ['driver' => 'sqs', 'queue' => 'sends.fifo'],
        'queue.connections.aeb-deferred' => ['driver' => 'deferred'],
        'queue.connections.aeb-background' => ['driver' => 'background'],
        'queue.connections.aeb-null' => ['driver' => 'null'],
        'queue.connections.aeb-failover' => ['driver' => 'failover', 'connections' => ['database', 'aeb-deferred']],
        'queue.connections.aeb-failover-held' => ['driver' => 'failover', 'connections' => ['database', 'redis']],
        'queue.connections.aeb-failover-empty' => ['driver' => 'failover', 'connections' => []],
    ]);
    $campaign = sendingCampaign([...($audience === 'addresses' ? ['audience' => 'addresses', 'lists' => []] : []), 'send_at' => new DateTimeImmutable($sendAt)->format(DATE_ATOM)]);
    sending()->setRecipients($campaign, 'pat@example.org', 'aeb-author');
    $reason = "This site's queue cannot hold a send until its time, so it would go at once; clear the send time, or ask for a queue that can.";

    expect(in_array($reason, sending()->sendRefusals($campaign), true))->toBe($refused);
})->with([
    'sync, scheduled' => ['sync', '+1 day', true],
    'sqs, past 15 minutes' => ['aeb-sqs', '+20 minutes', true],
    'sqs, within 15 minutes' => ['aeb-sqs', '+10 minutes', false],
    'database, scheduled' => ['database', '+1 day', false],
    'deferred' => ['aeb-deferred', '+1 day', true],
    'background' => ['aeb-background', '+1 day', true],
    'null' => ['aeb-null', '+1 day', true],
    'unknown' => ['aeb-missing', '+1 day', true],
    'failover to one that cannot' => ['aeb-failover', '+1 day', true],
    'failover to two that can' => ['aeb-failover-held', '+1 day', false],
    'failover to none' => ['aeb-failover-empty', '+1 day', true],
    'sqs fifo, which holds none' => ['aeb-fifo', '+10 minutes', true],
])->with(['addresses', 'lists']);

it('keeps a paste made after the send was frozen, and the paste of a send the queue refused', function (): void {
    Queue::fake();
    $campaign = sendingCampaign(['audience' => 'addresses', 'lists' => []]);
    sending()->setRecipients($campaign, 'pat@example.org', 'aeb-author');
    sending()->approve($campaign, 'aeb-approver');

    $id = sending()->send($campaign, 'aeb-sender');
    sending()->setRecipients($campaign, 'lee@example.org', 'aeb-author');
    app(SendStore::class)->purgeRecipients($id);

    expect(array_map(static fn (Recipient $recipient): string => $recipient->email, sending()->recipients($campaign)))->toBe(['lee@example.org']);

    $refused = sendingCampaign(['audience' => 'addresses', 'lists' => []]);
    sending()->setRecipients($refused, 'sam@example.org', 'aeb-author');
    sending()->approve($refused, 'aeb-approver');

    $bus = Mockery::mock(Bus::class);
    $bus->shouldReceive('dispatch')->andThrow(new RuntimeException('The queue is down.'));
    app()->instance(Bus::class, $bus);

    expect(fn (): string => sending()->send($refused, 'aeb-sender'))->toThrow(RuntimeException::class, 'The queue is down.')
        ->and(array_map(static fn (Recipient $recipient): string => $recipient->email, sending()->recipients($refused)))->toBe(['sam@example.org'])
        ->and(sending()->status($refused))->toBe(ApprovalStatus::Approved);
});

it('keeps what a job run as it is queued recorded when it fails, rather than calling the send never queued', function (): void {
    config(['queue.default' => 'sync']);
    $dispatcher = Mockery::mock(CampaignDispatcher::class);
    $dispatcher->shouldReceive('service')->andReturn('Sendy');
    $dispatcher->shouldReceive('dispatch')->andThrow(new RuntimeException('The connection dropped.'));
    app()->instance(CampaignDispatcher::class, $dispatcher);
    $disk = sendingDisk();
    app()->instance(SendStore::class, new SendStore($disk));
    $campaign = sendingCampaign();
    sending()->approve($campaign, 'aeb-approver');

    expect(fn (): string => sending()->send($campaign, 'aeb-sender'))->toThrow(RuntimeException::class, 'The connection dropped.');

    $outcomes = array_map(static fn (string $file): mixed => app(SendStore::class)->outcome(basename($file, '.json'))['state'] ?? null, $disk->files('aether-email-builder/sends'));
    expect($outcomes)->toBe(['uncertain'])
        ->and(sending()->status($campaign))->toBe(ApprovalStatus::Sent);
});

it('forgets a campaign’s pasted addresses once it is set to go to lists, or deleted', function (): void {
    $campaign = sendingCampaign(['audience' => 'addresses', 'lists' => []]);
    sending()->setRecipients($campaign, 'pat@example.org', 'aeb-author');
    ServiceProvider::forgetPastedRecipients($campaign, deleted: false);
    $kept = sending()->recipients($campaign);

    $campaign->set('audience', 'lists');
    ServiceProvider::forgetPastedRecipients($campaign, deleted: false);
    $switched = sending()->recipients($campaign);

    $deleted = sendingCampaign(['audience' => 'addresses', 'lists' => []]);
    sending()->setRecipients($deleted, 'lee@example.org', 'aeb-author');
    ServiceProvider::forgetPastedRecipients($deleted, deleted: true);

    expect([count($kept), $switched, sending()->recipients($deleted)])->toBe([1, [], []]);
});

it('purges a one-off send’s addresses when its job fails, and the campaign’s own once it may have gone', function (string $state, int $kept): void {
    Queue::fake();
    $campaign = sendingCampaign(['audience' => 'addresses', 'lists' => []]);
    sending()->setRecipients($campaign, 'pat@example.org', 'aeb-author');
    sending()->approve($campaign, 'aeb-approver');

    $id = sending()->send($campaign, 'aeb-sender');
    if ($state === 'dispatching') {
        app(SendStore::class)->dispatching($id);
    }

    new DispatchCampaignSend($id)->failed(new RuntimeException('The worker died.'));

    expect(app(SendStore::class)->record($id))->toBeNull()
        ->and(count(sending()->recipients($campaign)))->toBe($kept);
})->with(['before dispatching' => ['frozen', 1], 'while dispatching' => ['dispatching', 0]]);

it('sends replies to the author when asked, keeping the approved sender as From', function (): void {
    Queue::fake();
    $author = sendingUser('aeb-author', []);
    User::partialMock()->shouldReceive('find')->with('aeb-author')->andReturn($author);
    $campaign = sendingCampaign(['reply_to_author' => true]);
    sending()->approve($campaign, 'aeb-approver');
    $sender = frozenSend(sending()->send($campaign, 'aeb-sender'))->sender;

    expect([$sender->name, $sender->email, $sender->replyTo])->toBe(['UAMS News', 'news@example.org', 'aeb-author@example.test']);
});

it('refuses replies to an author with no email address', function (): void {
    $campaign = sendingCampaign(['reply_to_author' => true, 'author' => 'aeb-ghost']);

    expect(sendRefusal(fn () => sending()->approve($campaign, 'aeb-approver'))->reasons)
        ->toBe(["Replies cannot go to the campaign's author, who has no valid email address; turn that off, or set the author."]);
});

it('offers the recipients action on a one-off campaign to anyone who may edit it, and keeps what they paste', function (): void {
    $oneOff = sendingCampaign(['audience' => 'addresses', 'lists' => []]);
    $editor = sendingUser('aeb-editor', ['access cp', 'view campaigns entries', 'edit campaigns entries', 'edit other authors campaigns entries']);
    test()->actingAs($editor);
    $action = new SetCampaignRecipients;

    expect($action->visibleTo($oneOff))->toBeTrue()
        ->and($action->visibleTo(sendingCampaign()))->toBeFalse()
        ->and($action->authorize($editor, $oneOff))->toBeTrue()
        ->and($action->authorize(sendingUser('aeb-viewer', ['access cp', 'view campaigns entries']), $oneOff))->toBeFalse()
        ->and($action->run(collect([$oneOff]), ['recipients' => "Pat Doe <pat@example.org>\nlee@example.org"]))->toBe('Kept 2 recipients.')
        ->and(app(SendStore::class)->contributors(campaignKey($oneOff)))->toBe(['aeb-editor']);

    $action->items([$oneOff]);
    $fields = $action->fields();
    $prepared = $fields instanceof Fields ? $fields->preProcess() : null;
    $values = $prepared instanceof Fields ? $prepared->values() : null;
    if (! $values instanceof Illuminate\Support\Collection) {
        throw new RuntimeException('The fields did not preprocess.');
    }

    expect($values->all())->toBe(['recipients' => "Pat Doe <pat@example.org>\nlee@example.org"])
        ->and($action->run(collect([$oneOff]), ['recipients' => '']))->toBe('The recipients were removed.');
});

it('refuses a stored identifier that could leave its folder', function (): void {
    expect(fn () => app(SendStore::class)->approval('../secrets'))->toThrow(RuntimeException::class, "The identifier '../secrets' cannot name a stored file.");
});

it('registers the approval and send permissions in the add-on’s group', function (): void {
    Permission::boot();

    expect(Permission::get(ApproveCampaign::PERMISSION)->label())->toBe('Approve campaigns')
        ->and(Permission::get(ApproveCampaign::PERMISSION)->group())->toBe('aether_email_builder')
        ->and(Permission::get(SendCampaign::PERMISSION)->label())->toBe('Send campaigns')
        ->and(Permission::get(SendCampaign::PERMISSION)->group())->toBe('aether_email_builder');
});

it('offers approving and rejecting only with the approval permission, and sending only with the send permission', function (): void {
    $campaign = sendingCampaign();
    $view = ['access cp', 'view campaigns entries'];
    $approver = sendingUser('aeb-approver', [...$view, ApproveCampaign::PERMISSION]);
    $sender = sendingUser('aeb-sender', [...$view, SendCampaign::PERMISSION]);

    expect((new ApproveCampaign)->authorize($approver, $campaign))->toBeTrue()
        ->and((new RejectCampaign)->authorize($approver, $campaign))->toBeTrue()
        ->and((new SendCampaign)->authorize($approver, $campaign))->toBeFalse()
        ->and((new ApproveCampaign)->authorize($sender, $campaign))->toBeFalse()
        ->and((new RejectCampaign)->authorize($sender, $campaign))->toBeFalse()
        ->and((new SendCampaign)->authorize($sender, $campaign))->toBeTrue()
        ->and((new SendCampaign)->authorize(sendingUser('aeb-other', ['access cp', 'view pages entries', SendCampaign::PERMISSION]), $campaign))->toBeFalse()
        ->and((new SendCampaign)->authorize($sender, sendingList('aeb-list-x')))->toBeFalse()
        ->and((new SendCampaign)->visibleToBulk(collect([$campaign, $campaign])))->toBeFalse();
});

it('lists in the send dialog each reason the campaign cannot be sent, and what sending does once it can', function (): void {
    $campaign = sendingCampaign(['lists' => []]);
    $action = new SendCampaign;
    $action->items([$campaign]);

    expect($action->warningText())->toBe('This campaign cannot be sent yet: The campaign is not approved. Pick at least one list to send to.');

    $campaign->set('lists', ['aeb-list-news']);
    sending()->approve($campaign, 'aeb-approver');
    expect($action->warningText())->toBe('This sends the campaign, as approved, to its lists. It cannot be undone.');
});

it('tells an author in the approve dialog that someone else must approve, and runs the approval for another user', function (): void {
    $campaign = sendingCampaign();
    $action = new ApproveCampaign;
    $action->items([$campaign]);

    test()->actingAs(sendingUser('aeb-author', [ApproveCampaign::PERMISSION]));
    expect($action->warningText())->toBe('This campaign cannot be approved yet: You wrote or edited this campaign, so someone else must review it.');

    test()->actingAs(sendingUser('aeb-approver', [ApproveCampaign::PERMISSION]));
    expect($action->warningText())->toBe('This approves the campaign as it stands; any later change to its content or sending fields needs approving again.')
        ->and($action->run(collect([$campaign]), []))->toBe('Campaign approved.')
        ->and(sending()->status($campaign))->toBe(ApprovalStatus::Approved);
});

it('rejects through its action with the reason given, and sends through its action', function (): void {
    Queue::fake();
    $campaign = sendingCampaign();
    test()->actingAs(sendingUser('aeb-approver', [ApproveCampaign::PERMISSION]));

    expect((new RejectCampaign)->run(collect([$campaign]), ['reason' => 'Name the clinic.']))->toBe('Campaign rejected.')
        ->and(app(SendStore::class)->approval(campaignKey($campaign))?->reason)->toBe('Name the clinic.');

    sending()->approve($campaign, 'aeb-approver');
    expect((new SendCampaign)->run(collect([$campaign]), []))->toStartWith('Campaign queued to send as send ');
    Queue::assertPushed(DispatchCampaignSend::class, 1);
});

it('refuses a send while another send of the same campaign holds it, and freezes nothing', function (): void {
    Queue::fake();
    $campaign = sendingCampaign();
    sending()->approve($campaign, 'aeb-approver');
    $held = Cache::lock('aether-email-builder:campaign-send:'.campaignKey($campaign), 120);
    expect($held->get())->toBeTrue();

    try {
        expect(sendRefusal(fn (): string => sending()->send($campaign, 'aeb-sender'))->reasons)->toBe(['Another send of this campaign is in progress.'])
            ->and(sending()->status($campaign))->toBe(ApprovalStatus::Approved);
    } finally {
        $held->release();
    }

    Queue::assertNothingPushed();
    sending()->send($campaign, 'aeb-sender');
    Queue::assertPushed(DispatchCampaignSend::class, 1);
});

it('marks a send not queued and gives the approval back when the queue refuses its job', function (): void {
    $disk = sendingDisk();
    app()->instance(SendStore::class, new SendStore($disk));
    $campaign = sendingCampaign();
    sending()->approve($campaign, 'aeb-approver');
    $bus = Mockery::mock(Bus::class);
    $bus->shouldReceive('dispatch')->andThrow(new RuntimeException('The queue is down.'));
    app()->instance(Bus::class, $bus);

    expect(fn (): string => sending()->send($campaign, 'aeb-sender'))->toThrow(RuntimeException::class, 'The queue is down.')
        ->and(sending()->status($campaign))->toBe(ApprovalStatus::Approved);

    $sends = $disk->files('aether-email-builder/sends');
    expect($sends)->toHaveCount(1)
        ->and(app(SendStore::class)->outcome(basename($sends[0], '.json')))->toMatchArray(['state' => 'not_queued', 'error' => 'RuntimeException: The queue is down.']);
});

it('records why a send’s job failed: not dispatched before the dispatcher, uncertain after', function (string $state, string $expected): void {
    Queue::fake();
    $campaign = sendingCampaign();
    sending()->approve($campaign, 'aeb-approver');
    $id = sending()->send($campaign, 'aeb-sender');
    if ($state === 'dispatching') {
        app(SendStore::class)->dispatching($id);
    }

    new DispatchCampaignSend($id)->failed(new RuntimeException('The worker died.'));

    expect(app(SendStore::class)->outcome($id))->toMatchArray(['state' => $expected, 'error' => 'RuntimeException: The worker died.']);
})->with(['before dispatching' => ['frozen', 'not_dispatched'], 'while dispatching' => ['dispatching', 'uncertain']]);

it('leaves a send that already has an answer alone when its job fails afterward', function (): void {
    $dispatcher = new LogDispatcher(new NullLogger);
    $campaign = sendingCampaign();
    sending()->approve($campaign, 'aeb-approver');
    $id = sending()->send($campaign, 'aeb-sender');
    new DispatchCampaignSend($id)->handle(app(SendStore::class), $dispatcher, sending());

    new DispatchCampaignSend($id)->failed(new RuntimeException('Late.'));

    expect(app(SendStore::class)->outcome($id)['state'] ?? null)->toBe('sent');
});

it('runs a send’s job once, and not while another run holds the send', function (): void {
    Sleep::fake(syncWithCarbon: true);
    Queue::fake();
    $dispatcher = new LogDispatcher(new NullLogger);
    $campaign = sendingCampaign();
    sending()->approve($campaign, 'aeb-approver');
    $id = sending()->send($campaign, 'aeb-sender');
    $held = Cache::lock('aether-email-builder:send:'.$id, 600);
    expect($held->get())->toBeTrue();

    try {
        new DispatchCampaignSend($id)->handle(app(SendStore::class), $dispatcher, sending());
    } finally {
        $held->release();
    }

    expect($dispatcher->dispatched())->toBe([])
        ->and(app(SendStore::class)->outcome($id))->toBe(['state' => 'frozen'])
        ->and(array_map(fn (ReflectionAttribute $attribute): array => $attribute->getArguments(), new ReflectionClass(DispatchCampaignSend::class)->getAttributes(Tries::class)))->toBe([[1]]);
});

/**
 * A dispatcher that keeps what it is handed and says it sent it.
 */
function recordingDispatcher(): LogDispatcher
{
    return new LogDispatcher(new NullLogger);
}

/**
 * A scheduled campaign, approved and sent, whose job waits on a queue that holds it.
 *
 * @param  array<string, mixed>  $data  Data to set over the ready campaign's.
 * @return array{EntryObject, string} The campaign and its send's identifier.
 */
function scheduledSend(array $data = []): array
{
    Queue::fake();
    config(['queue.default' => 'database']);
    $campaign = sendingCampaign(['send_at' => now()->addDay()->startOfMinute()->toAtomString(), ...$data]);
    if (($data['audience'] ?? null) === 'addresses') {
        sending()->setRecipients($campaign, 'pat@example.org', 'aeb-author');
    }

    sending()->approve($campaign, 'aeb-approver');

    return [$campaign, sending()->send($campaign, 'aeb-sender')];
}

/**
 * Block a campaign whose list has the given value in its `provenance` field, or whose own `purpose` is it.
 *
 * @param  string  $value  The blocked value.
 */
function blockHostValue(string $value): void
{
    app(PreflightRules::class)->add(new readonly class($value) implements PreflightRule
    {
        public function __construct(private string $value) {}

        public function check(PreflightCampaign $campaign): array
        {
            $values = [$campaign->entry?->value('purpose'), ...array_map(static fn (CampaignList $list): mixed => $list->value('provenance'), $campaign->lists())];

            return in_array($this->value, $values, true) ? [Finding::blocker('host.value', "The value {$this->value} is blocked.", 'The host policy')] : [];
        }
    });
}

it('voids an approval when a field the host names changes, on the campaign or one of its lists, and not when another does', function (string $on, string $field, bool $voided): void {
    app(PreflightRules::class)->covers(campaign: ['purpose'])->covers(lists: ['provenance']);
    $campaign = sendingCampaign(['purpose' => 'news', 'note' => 'a']);
    $list = Entry::find('aeb-list-news');
    if (! $list instanceof EntryObject) {
        throw new RuntimeException('There is no list.');
    }

    $list->set('provenance', 'staff');
    $list->set('note', 'a');

    sending()->approve($campaign, 'aeb-approver');
    $before = sending()->status($campaign);

    ($on === 'campaign' ? $campaign : $list)->set($field, 'other');

    expect([$before, sending()->status($campaign)])->toBe([ApprovalStatus::Approved, $voided ? ApprovalStatus::Pending : ApprovalStatus::Approved]);
})->with([
    'a named campaign field' => ['campaign', 'purpose', true],
    'a campaign field not named' => ['campaign', 'note', false],
    'a named list field' => ['list', 'provenance', true],
    'a list field not named' => ['list', 'note', false],
]);

it('covers exactly what it did before on a host that names no field', function (): void {
    $campaign = sendingCampaign(['purpose' => 'news']);
    $before = sending()->fingerprint($campaign);
    $campaign->set('purpose', 'other');
    $message = app(CampaignCompiler::class)->compile($campaign);

    // The fingerprint v0.4.0 made, so an approval given before an upgrade still stands
    $site = Site::default();
    $expected = hash('sha256', json_encode([
        'Spring',
        [$message->subject, $message->preheader, $message->html->html, $message->text],
        ['sendy-news'],
        ['UAMS News', 'news@example.org', 'news@example.org'],
        null,
        'aggregate',
        ['site_name' => $site instanceof Statamic\Sites\Site ? $site->name() : null],
        Recipient::hash([]),
    ], JSON_THROW_ON_ERROR));

    expect([$before, sending()->fingerprint($campaign)])->toBe([$expected, $expected]);
});

it('keeps the named fields’ values on the frozen record as they were at the send', function (): void {
    Queue::fake();
    app(PreflightRules::class)->covers(campaign: ['purpose', 'unset'], lists: ['provenance']);
    $campaign = sendingCampaign(['purpose' => 'news']);
    $list = Entry::find('aeb-list-news');
    if ($list instanceof EntryObject) {
        $list->set('provenance', 'staff');
    }

    sending()->approve($campaign, 'aeb-approver');
    $id = sending()->send($campaign, 'aeb-sender');
    $campaign->set('purpose', 'other');
    if ($list instanceof EntryObject) {
        $list->set('provenance', 'other');
    }

    $fields = ['campaign' => ['purpose' => 'news', 'unset' => null], 'lists' => ['aeb-list-news' => ['provenance' => 'staff']]];
    expect(frozenSend($id)->fields)->toBe($fields)
        ->and(frozenSend($id)->withRecipients([])->fields)->toBe($fields);
});

it('refuses a blank handle among the fields an approval covers, and counts a repeated one once', function (): void {
    $rules = app(PreflightRules::class);
    $rules->covers(['purpose', 'purpose'], ['provenance'])->covers(['purpose'], ['provenance', 'basis']);

    expect([$rules->campaignFields(), $rules->listFields()])->toBe([['purpose'], ['provenance', 'basis']])
        ->and(fn () => $rules->covers(campaign: [' ']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $rules->covers(lists: ['']))->toThrow(InvalidArgumentException::class);
});

it('does not dispatch a scheduled send that a rule blocks when it is due, and records the rule and authority', function (bool $oneOff): void {
    blockHostValue('patients');
    [$campaign, $id] = scheduledSend($oneOff ? ['audience' => 'addresses', 'lists' => []] : []);
    $list = Entry::find('aeb-list-news');
    if ($list instanceof EntryObject) {
        $list->set('provenance', 'patients');
    }

    if ($oneOff) {
        config(['aether-email-builder.brand.default.postal_address' => null]);
    }

    test()->travel(2)->days();
    $dispatcher = recordingDispatcher();
    new DispatchCampaignSend($id)->handle(app(SendStore::class), $dispatcher, sending());

    $outcome = app(SendStore::class)->outcome($id) ?? [];
    $blockers = is_array($outcome['blockers'] ?? null) ? $outcome['blockers'] : [];
    expect($dispatcher->dispatched())->toBe([])
        ->and($outcome['state'] ?? null)->toBe('blocked')
        ->and($blockers[0] ?? null)->toMatchArray($oneOff ? ['rule' => 'generic.postal_address'] : ['message' => 'The value patients is blocked.', 'authority' => 'The host policy'])
        ->and(array_column($blockers, 'rule'))->toBe([$oneOff ? 'generic.postal_address' : 'host.value'])
        ->and(count(sending()->recipients($campaign)))->toBe($oneOff ? 1 : 0)
        ->and(app(SendStore::class)->record($id) instanceof SendRecord)->toBe(! $oneOff);
})->with(['list send' => false, 'one-off' => true]);

it('sends a scheduled send that still passes when it is due, telling the service to send now', function (): void {
    [, $id] = scheduledSend();
    $dispatcher = recordingDispatcher();
    test()->travel(2)->days();
    new DispatchCampaignSend($id)->handle(app(SendStore::class), $dispatcher, sending());

    expect(array_map(static fn (SendRecord $record): array => [$record->id, $record->sendAt], $dispatcher->dispatched()))->toBe([[$id, null]])
        ->and(app(SendStore::class)->outcome($id))->toMatchArray(['state' => 'sent']);
});

it('leaves the time on a send whose job runs before it, for the service to hold', function (): void {
    [, $id] = scheduledSend();
    $dispatcher = recordingDispatcher();
    new DispatchCampaignSend($id)->handle(app(SendStore::class), $dispatcher, sending());

    expect($dispatcher->dispatched()[0]->sendAt?->getTimestamp())->toBe(now()->addDay()->startOfMinute()->getTimestamp());
});

it('checks a due send as it was frozen, whatever was edited on the campaign since', function (string $approved, string $edited, string $blocked, string $state): void {
    [$campaign, $id] = scheduledSend(['purpose' => $approved]);
    blockHostValue($blocked);
    $campaign->set('purpose', $edited);
    $campaign->set('subject', '');
    $campaign->set('email_builder', 'not a list of blocks');
    $campaign->blueprint('gone');
    test()->travel(2)->days();
    new DispatchCampaignSend($id)->handle(app(SendStore::class), recordingDispatcher(), sending());

    expect(app(SendStore::class)->outcome($id)['state'] ?? null)->toBe($state)
        ->and($campaign->value('purpose'))->toBe($edited);
})->with([
    'an edit cannot clear a blocker' => ['fundraising', 'news', 'fundraising', 'blocked'],
    'an edit cannot add one' => ['news', 'fundraising', 'fundraising', 'sent'],
]);

it('does not dispatch a due send whose campaign or list is gone, or whose list has another Sendy ID', function (Closure $change, string $rule): void {
    [, $id] = scheduledSend();
    $change();
    test()->travel(2)->days();
    $dispatcher = recordingDispatcher();
    new DispatchCampaignSend($id)->handle(app(SendStore::class), $dispatcher, sending());

    $outcome = app(SendStore::class)->outcome($id) ?? [];
    expect($dispatcher->dispatched())->toBe([])
        ->and(array_column(is_array($outcome['blockers'] ?? null) ? $outcome['blockers'] : [], 'rule'))->toBe([$rule]);
})->with([
    'the campaign is deleted' => [fn () => Entry::swap(Mockery::mock(EntryRepository::class)->shouldReceive('find')->andReturnNull()->getMock()), CampaignSending::CAMPAIGN_GONE],
    'the list is unpublished' => [function (): void {
        $list = Entry::find('aeb-list-news');
        if ($list instanceof EntryObject) {
            $list->published(false);
        }
    }, CampaignSending::LISTS_CHANGED],
    'the sender is no longer approved' => [function (): void {
        config(['aether-email-builder.sending.senders' => []]);
        app()->forgetInstance(Senders::class);
    }, CampaignSending::SENDER_CHANGED],
    'the sender has another address' => [function (): void {
        config(['aether-email-builder.sending.senders.news.email' => 'other@example.org', 'aether-email-builder.sending.senders.news.reply_to' => 'news@example.org']);
        app()->forgetInstance(Senders::class);
    }, CampaignSending::SENDER_CHANGED],
    'the sender has another reply address' => [function (): void {
        config(['aether-email-builder.sending.senders.news.reply_to' => 'other@example.org']);
        app()->forgetInstance(Senders::class);
    }, CampaignSending::SENDER_CHANGED],
    'the list has another Sendy ID' => [function (): void {
        $list = Entry::find('aeb-list-news');
        if ($list instanceof EntryObject) {
            $list->set('sendy_list_id', 'sendy-other');
        }
    }, CampaignSending::LISTS_CHANGED],
]);

it('checks a send frozen before its campaign’s values were kept against the campaign as it is', function (): void {
    $disk = sendingDisk();
    app()->instance(SendStore::class, new SendStore($disk));
    [$campaign, $id] = scheduledSend(['purpose' => 'news']);
    $path = "aether-email-builder/sends/{$id}.json";
    $stored = json_decode((string) $disk->get($path), true);
    $stored = is_array($stored) ? $stored : [];
    unset($stored['values'], $stored['template'], $stored['fields']);
    $disk->put($path, json_encode($stored, JSON_THROW_ON_ERROR));
    blockHostValue('fundraising');
    $campaign->set('purpose', 'fundraising');

    expect(frozenSend($id)->fields)->toBe(['campaign' => [], 'lists' => []])
        ->and(array_map(static fn (Finding $finding): string => $finding->rule, sending()->dueBlockers($id, frozenSend($id))))->toBe(['host.value']);
});

it('cancels a scheduled send before its time, and gives its approval back', function (bool $oneOff): void {
    [$campaign, $id] = scheduledSend($oneOff ? ['audience' => 'addresses', 'lists' => []] : []);
    expect(sending()->waitingSends($campaign))->toBe([$id])
        ->and(sending()->status($campaign))->toBe(ApprovalStatus::Sent);

    sending()->cancel($campaign, 'aeb-sender');
    test()->travel(2)->days();
    $dispatcher = recordingDispatcher();
    new DispatchCampaignSend($id)->handle(app(SendStore::class), $dispatcher, sending());

    expect($dispatcher->dispatched())->toBe([])
        ->and(app(SendStore::class)->outcome($id))->toMatchArray(['state' => 'canceled', 'by' => 'aeb-sender'])
        ->and(sending()->status($campaign))->toBe(ApprovalStatus::Approved)
        ->and(app(SendStore::class)->approval(campaignKey($campaign))?->userId)->toBe('aeb-approver')
        ->and(sending()->waitingSends($campaign))->toBe([])
        ->and(count(sending()->recipients($campaign)))->toBe($oneOff ? 1 : 0)
        ->and(app(SendStore::class)->record($id) instanceof SendRecord)->toBe(! $oneOff)
        ->and(sendRefusal(fn () => sending()->cancel($campaign, 'aeb-sender'))->reasons)->toBe(['The campaign has no scheduled send waiting.']);
})->with(['list send' => false, 'one-off' => true]);

it('cancels every send of a campaign that is waiting, and lists no send that goes at once', function (): void {
    [$campaign, $first] = scheduledSend();
    sending()->approve($campaign, 'aeb-approver');
    $second = sending()->send($campaign, 'aeb-sender');
    $now = sendingCampaign();
    sending()->approve($now, 'aeb-approver');
    sending()->send($now, 'aeb-sender');

    $waiting = sending()->waitingSends($campaign);

    sending()->cancel($campaign, 'aeb-sender');

    expect($waiting)->toBe([$first, $second])
        ->and(sending()->waitingSends($now))->toBe([])
        ->and([app(SendStore::class)->outcome($first)['state'] ?? null, app(SendStore::class)->outcome($second)['state'] ?? null])->toBe(['canceled', 'canceled']);
});

it('leaves a later decision on the campaign alone when it cancels', function (): void {
    [$campaign] = scheduledSend();
    sending()->reject($campaign, 'aeb-approver', 'Wrong date.');

    sending()->cancel($campaign, 'aeb-sender');

    expect(sending()->status($campaign))->toBe(ApprovalStatus::Rejected);
});

it('refuses to cancel a send that is being dispatched, or while its campaign is being sent, and frees what it held', function (): void {
    [$campaign, $id] = scheduledSend();
    $reasons = [];
    foreach ([DispatchCampaignSend::lockName($id), 'aether-email-builder:campaign-send:'.campaignKey($campaign)] as $name) {
        $held = Cache::lock($name, 600);
        $held->get();
        $reasons[] = sendRefusal(fn () => sending()->cancel($campaign, 'aeb-sender'))->reasons;
        $held->release();
    }

    expect($reasons)->toBe([['Its time has come, and it is being sent.'], ['Another send of this campaign is in progress.']])
        ->and(app(SendStore::class)->outcome($id))->toBe(['state' => 'frozen']);

    sending()->cancel($campaign, 'aeb-sender');
    expect(Cache::lock(DispatchCampaignSend::lockName($id), 5)->get())->toBeTrue();
});

it('offers canceling only on a campaign with a send waiting, to a user with the send permission', function (): void {
    [$campaign, $id] = scheduledSend();
    $action = new CancelScheduledSend;
    Gate::before(static fn (mixed $user, string $ability): ?bool => $ability === 'view' ? true : null);
    test()->actingAs(sendingUser('aeb-sender', [SendCampaign::PERMISSION]));

    expect([$action->visibleTo($campaign), $action->visibleTo(sendingCampaign()), $action->visibleTo('text')])->toBe([true, false, false])
        ->and($action->authorize(sendingUser('aeb-sender', [SendCampaign::PERMISSION]), $campaign))->toBeTrue()
        ->and($action->authorize(sendingUser('aeb-approver', [ApproveCampaign::PERMISSION]), $campaign))->toBeFalse()
        ->and($action->run(collect([$campaign]), []))->toBe('Scheduled send canceled.')
        ->and(app(SendStore::class)->outcome($id))->toMatchArray(['state' => 'canceled', 'by' => 'aeb-sender'])
        ->and($action->visibleTo($campaign))->toBeFalse()
        ->and([CancelScheduledSend::title(), $action->buttonText(), $action->confirmationText()])->toBe(['Cancel scheduled send', 'Cancel the send', 'The scheduled send will not go out. The campaign can be sent again without a new approval if it has not changed.']);
});

it('says in the send dialog that a scheduled campaign is held and checked again', function (): void {
    config(['queue.default' => 'database']);
    $campaign = sendingCampaign(['send_at' => now()->addDay()->toAtomString()]);
    sending()->approve($campaign, 'aeb-approver');

    $action = new SendCampaign;
    $action->items(collect([$campaign]));

    expect($action->warningText())->toBe('This holds the campaign, as approved, until its send time. It is checked again then, and is not sent if a rule blocks it. It can be canceled until then.')
        ->and(array_map(CampaignSending::isScheduled(...), [$campaign, sendingCampaign(), sendingCampaign(['send_at' => 'not a date'])]))->toBe([true, false, false]);
});

it('does not dispatch a due send when a field the approval covers changed on its list, and does when another did', function (string $field, mixed $value, string $state): void {
    app(PreflightRules::class)->covers(lists: ['provenance', 'weight']);
    sendingCampaign();
    $list = Entry::find('aeb-list-news');
    if (! $list instanceof EntryObject) {
        throw new RuntimeException('There is no list.');
    }

    $list->set('provenance', 'staff');
    $list->set('weight', 1.0);
    [, $id] = scheduledSend();
    $list->set($field, $value);
    test()->travel(2)->days();
    new DispatchCampaignSend($id)->handle(app(SendStore::class), recordingDispatcher(), sending());

    $outcome = app(SendStore::class)->outcome($id) ?? [];
    expect($outcome['state'] ?? null)->toBe($state)
        ->and(array_column(is_array($outcome['blockers'] ?? null) ? $outcome['blockers'] : [], 'rule'))->toBe($state === 'blocked' ? [CampaignSending::LISTS_CHANGED] : []);
})->with([
    'a covered field' => ['provenance', 'alumni', 'blocked'],
    'a field not covered' => ['note', 'other', 'sent'],
    'none, with a value of 1.0' => ['weight', 1.0, 'sent'],
]);

it('shows the rules of a due send the message and blocks it was frozen with, not a new compile', function (): void {
    [$campaign, $id] = scheduledSend();
    $html = app(CampaignCompiler::class)->compile($campaign)->html->html;
    $blocks = app(CampaignCompiler::class)->read($campaign)->blocks;
    $rule = new class implements PreflightRule
    {
        /** @var list<PreflightCampaign> */
        public array $seen = [];

        public function check(PreflightCampaign $campaign): array
        {
            $this->seen[] = $campaign;

            return [];
        }
    };
    app(PreflightRules::class)->add($rule);
    config(['aether-email-builder.brand.default.postal_address' => "9 Other Street\nSpringfield, AR 72000"]);
    $path = "aether-email-builder/sends/{$id}.json";
    $changed = [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Only on the record']]]];
    $disk = new ReflectionProperty(SendStore::class, 'disk')->getValue(app(SendStore::class));
    if (! $disk instanceof Filesystem) {
        throw new RuntimeException('There is no disk.');
    }

    $stored = json_decode((string) $disk->get($path), true);
    $stored = is_array($stored) ? $stored : [];

    $frozenBlocks = $stored['blocks'] ?? null;
    $disk->put($path, json_encode([...$stored, 'blocks' => $changed], JSON_THROW_ON_ERROR));

    sending()->dueBlockers($id, frozenSend($id));

    expect($frozenBlocks)->toBe($blocks)
        ->and($rule->seen)->toHaveCount(1)
        ->and($rule->seen[0]->compiled?->html->html)->toBe($html)
        ->and($rule->seen[0]->source->blocks)->toBe($changed);
});

it('checks a due localized send with the values it inherited when frozen, and computes no field twice', function (): void {
    Collection::computed(ServiceProvider::campaignCollection(), 'label', static fn (EntryObject $entry, mixed $value): string => 'News: '.(is_string($value) ? $value : ''));
    $origin = sendingCampaign(['purpose' => 'news', 'label' => 'a', 'weight' => 1.0]);
    [$campaign] = scheduledSend(['purpose' => null]);
    $campaign->remove('purpose');
    $campaign->origin($origin);

    $collection = $campaign->collection();
    if (! $collection instanceof CollectionObject) {
        throw new RuntimeException('There is no collection.');
    }

    $collection->cascade(['region' => 'central']);
    Blink::put('origin-Entry-'.campaignKey($campaign), $origin);

    sending()->cancel($campaign, 'aeb-sender');
    sending()->approve($campaign, 'aeb-approver');

    $id = sending()->send($campaign, 'aeb-sender');

    $origin->set('purpose', 'other');
    $origin->set('added', 'later');

    $collection->cascade(['region' => 'north']);

    $seen = [];
    app(PreflightRules::class)->add(new class($seen) implements PreflightRule
    {
        /** @param  array<mixed>  $seen */
        public function __construct(private array &$seen) {}

        public function check(PreflightCampaign $campaign): array
        {
            $this->seen = [$campaign->entry?->value('purpose'), $campaign->entry?->value('added'), $campaign->entry?->value('label'), $campaign->entry?->value('weight'), $campaign->entry?->value('region')];

            return [];
        }
    });
    // Read the live campaign first, since the frozen copy forgets the origin kept for the request
    $live = [$campaign->value('purpose'), $campaign->value('added')];
    sending()->dueBlockers($id, frozenSend($id));

    expect($seen)->toBe(['news', null, 'News: a', 1.0, 'central'])
        ->and($live)->toBe(['other', 'later']);
});

it('keeps a one-off’s pasted addresses on the campaign when a rule fails while its due send is checked', function (): void {
    [$campaign, $id] = scheduledSend(['audience' => 'addresses', 'lists' => []]);
    app(PreflightRules::class)->add(new class implements PreflightRule
    {
        public function check(PreflightCampaign $campaign): array
        {
            throw new RuntimeException('The rule failed.');
        }
    });
    $dispatcher = recordingDispatcher();
    $job = new DispatchCampaignSend($id);

    expect(fn () => $job->handle(app(SendStore::class), $dispatcher, sending()))->toThrow(RuntimeException::class, 'The rule failed.');
    $job->failed(new RuntimeException('The rule failed.'));

    expect($dispatcher->dispatched())->toBe([])
        ->and(app(SendStore::class)->outcome($id))->toMatchArray(['state' => 'not_dispatched'])
        ->and(sending()->recipients($campaign))->toHaveCount(1)
        ->and(app(SendStore::class)->record($id))->toBeNull();
});

it('waits out a cancellation that holds a due send, then sends it if it was not canceled', function (): void {
    [, $id] = scheduledSend();
    test()->travel(2)->days();
    Sleep::fake(syncWithCarbon: true);
    Cache::lock(DispatchCampaignSend::lockName($id), DispatchCampaignSend::CANCEL_SECONDS)->get();
    $dispatcher = recordingDispatcher();
    new DispatchCampaignSend($id)->handle(app(SendStore::class), $dispatcher, sending());

    expect($dispatcher->dispatched())->toHaveCount(1);
});

it('cancels each send it can when another is being dispatched, and says so', function (): void {
    [$campaign, $first] = scheduledSend();
    sending()->approve($campaign, 'aeb-approver');
    $second = sending()->send($campaign, 'aeb-sender');
    Cache::lock(DispatchCampaignSend::lockName($first), 600)->get();

    $refused = sendRefusal(fn () => sending()->cancel($campaign, 'aeb-sender'));

    expect($refused->reasons)->toBe(['The time of one has come, and it is being sent. The others are canceled.'])
        ->and($refused->getMessage())->toContain('Not every scheduled send was canceled.')
        ->and([app(SendStore::class)->outcome($first)['state'] ?? null, app(SendStore::class)->outcome($second)['state'] ?? null])->toBe(['frozen', 'canceled'])
        ->and(sending()->status($campaign))->toBe(ApprovalStatus::Approved);
});

it('blocks no due send that replies to its author over the sender’s own reply address', function (): void {
    [$campaign, $id] = scheduledSend();
    $record = frozenSend($id);
    $frozen = app(SendStore::class)->frozenCampaign($id);
    $values = [...$frozen['values'] ?? [], CampaignSending::REPLY_TO_AUTHOR_FIELD => true];
    $toAuthor = new SendRecord('to-author', $record->title, $record->message, $record->listIds, new Sender($record->sender->name, $record->sender->email, 'author@example.org'), $record->sendAt, $record->tracking);
    app(SendStore::class)->freeze($toAuthor, campaignKey($campaign), 'default', 'aeb-sender', 'aeb-approver', $values, $frozen['template'] ?? '');

    expect(sending()->dueBlockers('to-author', $toAuthor))->toBe([]);
});

/**
 * A dispatcher that fails every send with one answer.
 *
 * @param  bool  $uncertain  Whether the service may have taken the send.
 */
function failingDispatcher(bool $uncertain): CampaignDispatcher
{
    return new readonly class($uncertain) implements CampaignDispatcher
    {
        public function __construct(private bool $uncertain) {}

        public function service(): string
        {
            return 'Sendy';
        }

        public function dispatch(SendRecord $record): DispatchResult
        {
            throw $this->uncertain
                ? DispatchFailed::uncertain('Sendy', $record->id, 'No answer.')
                : DispatchFailed::refused('Sendy', $record->id, 'Invalid API key');
        }
    };
}

it('emails whoever scheduled a send when it is stopped at its time, with why, and not when it was sent', function (string $case, ?string $reason): void {
    Mail::fake();
    $user = sendingUser('aeb-sender', []);
    User::partialMock()->shouldReceive('find')->with('aeb-sender')->andReturn($user);
    [, $id] = scheduledSend(['title' => "Spring\nnews"]);
    test()->travel(2)->days();
    $job = new DispatchCampaignSend($id);
    if ($case === 'blocked') {
        config(['aether-email-builder.brand.default.postal_address' => null]);
    }

    if ($case === 'failed') {
        $job->failed(new RuntimeException('Secret detail.'));
    } else {
        $job->handle(app(SendStore::class), match ($case) {
            'refused' => failingDispatcher(false),
            default => recordingDispatcher(),
        }, sending());
    }

    if ($reason === null) {
        Mail::assertNothingOutgoing();

        return;
    }

    Mail::assertQueuedCount(1);
    Mail::assertQueued(StoppedSendMail::class, fn (StoppedSendMail $mail): bool => $mail->hasTo('aeb-sender@example.test')
        && $mail->envelope()->subject === 'Not sent: Spring news'
        && str_contains($mail->textPart(), 'The campaign "Spring news" was due to go out')
        && str_contains($mail->textPart(), '- ')
        && str_contains($mail->textPart(), $reason)
        && ! str_contains($mail->textPart(), 'Secret detail'));
})->with([
    'blocked by a rule' => ['blocked', 'postal address'],
    'refused by the service' => ['refused', 'Sendy refused it: Invalid API key'],
    'an error before the hand-over' => ['failed', "The site's log says what it was."],
    'sent' => ['sent', null],
]);

it('emails nobody about a stopped send that had no time set', function (): void {
    Mail::fake();
    Queue::fake();
    $user = sendingUser('aeb-sender', []);
    User::partialMock()->shouldReceive('find')->with('aeb-sender')->andReturn($user);
    $campaign = sendingCampaign();
    sending()->approve($campaign, 'aeb-approver');
    $id = sending()->send($campaign, 'aeb-sender');

    new DispatchCampaignSend($id)->handle(app(SendStore::class), failingDispatcher(false), sending());

    Mail::assertNothingOutgoing();
    expect(app(SendStore::class)->outcome($id)['state'] ?? null)->toBe('refused');
});

it('keeps a stopped send’s outcome, and logs it, when the email cannot be sent', function (string $case, string $level): void {
    $user = sendingUser('aeb-sender', []);
    if ($case === 'no address') {
        $user->email('');
    }

    User::partialMock()->shouldReceive('find')->with('aeb-sender')->andReturn($user);
    if ($case === 'mail down') {
        Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('The mailer is down.'));
    } else {
        Mail::fake();
    }

    [, $id] = scheduledSend();
    config(['aether-email-builder.brand.default.postal_address' => null]);
    test()->travel(2)->days();
    $log = Log::spy();

    new DispatchCampaignSend($id)->handle(app(SendStore::class), recordingDispatcher(), sending());

    expect(app(SendStore::class)->outcome($id)['state'] ?? null)->toBe('blocked');
    $log->shouldHaveReceived($level)->withArgs(fn (string $message, array $context = []): bool => str_contains($message, 'scheduled campaign send was stopped') && ($context['send_record'] ?? null) === $id)->once();
})->with(['no address' => ['no address', 'warning'], 'mail down' => ['mail down', 'error']]);

it('tells whoever scheduled a stopped send before its addresses are purged, which could fail', function (string $case): void {
    [, $id] = scheduledSend(['audience' => 'addresses', 'lists' => []]);
    $user = sendingUser('aeb-sender', []);
    User::partialMock()->shouldReceive('find')->with('aeb-sender')->andReturn($user);
    if ($case === 'blocked') {
        config(['aether-email-builder.brand.default.postal_address' => null]);
    }

    $held = null;
    Mail::shouldReceive('to')->once()->andReturnUsing(function () use (&$held, $id): never {
        $held = app(SendStore::class)->record($id) instanceof SendRecord;

        throw new RuntimeException('The mailer is down.');
    });
    test()->travel(2)->days();
    $job = new DispatchCampaignSend($id);
    if ($case === 'failed') {
        $job->failed(new RuntimeException('The rule failed.'));
    } else {
        $job->handle(app(SendStore::class), failingDispatcher(false), sending());
    }

    expect($held)->toBeTrue()
        ->and(app(SendStore::class)->record($id))->toBeNull();
})->with(['blocked', 'refused', 'failed']);

/**
 * Run a scheduled send so that it ends uncertain: by the service's answer, or by an error after the hand-over began.
 *
 * @param  string  $case  `answer` or `error`.
 * @param  string  $id  The send's identifier.
 */
function endUncertain(string $case, string $id): void
{
    if ($case === 'answer') {
        new DispatchCampaignSend($id)->handle(app(SendStore::class), failingDispatcher(true), sending());

        return;
    }

    app()->instance(CampaignDispatcher::class, failingDispatcher(true));
    app(SendStore::class)->dispatching($id);
    new DispatchCampaignSend($id)->failed(new RuntimeException('Secret detail.'));
}

it('emails whoever scheduled a send that may have gone out, to check the service before sending again', function (string $case): void {
    Mail::fake();
    $user = sendingUser('aeb-sender', []);
    User::partialMock()->shouldReceive('find')->with('aeb-sender')->andReturn($user);
    [, $id] = scheduledSend(['title' => "Spring\nnews", 'audience' => 'addresses', 'lists' => []]);
    test()->travel(2)->days();

    endUncertain($case, $id);

    expect(app(SendStore::class)->outcome($id)['state'] ?? null)->toBe('uncertain');
    Mail::assertQueuedCount(1);
    Mail::assertQueued(UncertainSendMail::class, function (UncertainSendMail $mail): bool {
        $text = $mail->textPart();

        return $mail->hasTo('aeb-sender@example.test')
            && $mail->envelope()->subject === 'May have gone out: Spring news'
            && str_contains($text, 'The campaign "Spring news" was due to go out, but this site could not confirm that it did.')
            && str_contains($text, 'Do not send it again until you know')
            && str_contains($mail->render(), 'look in the sending service (Sendy)')
            && ! str_contains($text, 'It was sent to nobody')
            && ! str_contains($text, 'pat@example.org')
            && ! str_contains($text, 'No answer.')
            && ! str_contains($text, 'Secret detail');
    });
})->with(['the service gave no clear answer' => ['answer'], 'an error after the hand-over began' => ['error']]);

it('emails nobody about an uncertain send that had no time set', function (string $case): void {
    Mail::fake();
    Queue::fake();
    $user = sendingUser('aeb-sender', []);
    User::partialMock()->shouldReceive('find')->with('aeb-sender')->andReturn($user);
    $campaign = sendingCampaign();
    sending()->approve($campaign, 'aeb-approver');
    $id = sending()->send($campaign, 'aeb-sender');

    endUncertain($case, $id);

    Mail::assertNothingOutgoing();
    expect(app(SendStore::class)->outcome($id)['state'] ?? null)->toBe('uncertain');
})->with(['answer', 'error']);

it('keeps an uncertain send’s outcome, and logs it, when the email cannot be sent', function (string $case): void {
    $user = sendingUser('aeb-sender', []);
    User::partialMock()->shouldReceive('find')->with('aeb-sender')->andReturn($user);
    Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('The mailer is down.'));
    [, $id] = scheduledSend();
    test()->travel(2)->days();
    $log = Log::spy();

    endUncertain($case, $id);

    expect(app(SendStore::class)->outcome($id)['state'] ?? null)->toBe('uncertain');
    $log->shouldHaveReceived('error')->withArgs(fn (string $message, array $context = []): bool => str_contains($message, 'scheduled campaign send may have gone out could not be sent') && ($context['send_record'] ?? null) === $id)->once();
})->with(['answer', 'error']);

it('emails once about an uncertain send that the queue failed while its first run was still going', function (): void {
    Mail::fake();
    $user = sendingUser('aeb-sender', []);
    User::partialMock()->shouldReceive('find')->with('aeb-sender')->andReturn($user);
    [, $id] = scheduledSend();
    test()->travel(2)->days();
    $job = new DispatchCampaignSend($id);

    // The queue takes the running job for dead and fails it, and then the service times out
    $dispatcher = new readonly class($job) implements CampaignDispatcher
    {
        public function __construct(private DispatchCampaignSend $job) {}

        public function service(): string
        {
            return 'Sendy';
        }

        public function dispatch(SendRecord $record): DispatchResult
        {
            $this->job->failed(new RuntimeException('Attempted too many times.'));

            throw DispatchFailed::uncertain('Sendy', $record->id, 'timed out');
        }
    };
    app()->instance(CampaignDispatcher::class, $dispatcher);
    $job->handle(app(SendStore::class), $dispatcher, sending());

    Mail::assertQueuedCount(1);
    Mail::assertQueued(UncertainSendMail::class);
});
