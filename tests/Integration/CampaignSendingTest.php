<?php

declare(strict_types=1);

use Illuminate\Contracts\Bus\Dispatcher as Bus;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Psr\Log\NullLogger;
use Statamic\Auth\File\User as UserObject;
use Statamic\Auth\PermissionCache;
use Statamic\Entries\Entry as EntryObject;
use Statamic\Events\EntrySaved;
use Statamic\Facades\Blink;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Permission;
use Statamic\Facades\Site;
use Statamic\Facades\User;
use UAMSWeb\Aether\EmailBuilder\Actions\ApproveCampaign;
use UAMSWeb\Aether\EmailBuilder\Actions\RejectCampaign;
use UAMSWeb\Aether\EmailBuilder\Actions\SendCampaign;
use UAMSWeb\Aether\EmailBuilder\Dispatch\CampaignDispatcher;
use UAMSWeb\Aether\EmailBuilder\Dispatch\DispatchFailed;
use UAMSWeb\Aether\EmailBuilder\Dispatch\DispatchResult;
use UAMSWeb\Aether\EmailBuilder\Dispatch\LogDispatcher;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Senders;
use UAMSWeb\Aether\EmailBuilder\Dispatch\SendRecord;
use UAMSWeb\Aether\EmailBuilder\Dns\DnsResolver;
use UAMSWeb\Aether\EmailBuilder\Jobs\DispatchCampaignSend;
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
    new DispatchCampaignSend($id)->handle(app(SendStore::class), $dispatcher);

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

    new DispatchCampaignSend($id)->handle(app(SendStore::class), $failing);
    new DispatchCampaignSend($id)->handle(app(SendStore::class), $failing);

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

    expect(fn () => new DispatchCampaignSend($id)->handle(app(SendStore::class), $dying))->toThrow(LogicException::class)
        ->and(app(SendStore::class)->outcome($id)['state'] ?? null)->toBe('dispatching');
});

it('stores no subscriber address: an approved, frozen and dispatched send holds only the sender’s', function (): void {
    $disk = sendingDisk();
    app()->instance(SendStore::class, new SendStore($disk));
    $campaign = sendingCampaign();
    sending()->approve($campaign, 'aeb-approver');
    $id = sending()->send($campaign, 'aeb-sender');

    $addresses = [];
    foreach ($disk->allFiles() as $file) {
        preg_match_all('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', (string) $disk->get($file), $found);
        $addresses = [...$addresses, ...$found[0]];
    }

    expect(app(SendStore::class)->outcome($id))->toMatchArray(['state' => 'sent'])
        ->and($disk->allFiles())->toHaveCount(2)
        ->and(array_values(array_unique($addresses)))->toBe(['news@example.org']);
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
    new DispatchCampaignSend($id)->handle(app(SendStore::class), $dispatcher);

    new DispatchCampaignSend($id)->failed(new RuntimeException('Late.'));

    expect(app(SendStore::class)->outcome($id)['state'] ?? null)->toBe('sent');
});

it('runs a send’s job once, and not while another run holds the send', function (): void {
    Queue::fake();
    $dispatcher = new LogDispatcher(new NullLogger);
    $campaign = sendingCampaign();
    sending()->approve($campaign, 'aeb-approver');
    $id = sending()->send($campaign, 'aeb-sender');
    $held = Cache::lock('aether-email-builder:send:'.$id, 600);
    expect($held->get())->toBeTrue();

    try {
        new DispatchCampaignSend($id)->handle(app(SendStore::class), $dispatcher);
    } finally {
        $held->release();
    }

    expect($dispatcher->dispatched())->toBe([])
        ->and(app(SendStore::class)->outcome($id))->toBe(['state' => 'frozen'])
        ->and(array_map(fn (ReflectionAttribute $attribute): array => $attribute->getArguments(), new ReflectionClass(DispatchCampaignSend::class)->getAttributes(Tries::class)))->toBe([[1]]);
});
