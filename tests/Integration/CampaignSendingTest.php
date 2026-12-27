<?php

declare(strict_types=1);

use Illuminate\Contracts\Bus\Dispatcher as Bus;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Psr\Log\NullLogger;
use Statamic\Entries\Entry as EntryObject;
use Statamic\Events\EntrySaved;
use Statamic\Facades\Entry;
use Statamic\Facades\Permission;
use Statamic\Facades\Site;
use Statamic\Facades\User;
use Statamic\Fields\Fields;
use UAMSWeb\Aether\EmailBuilder\Actions\ApproveCampaign;
use UAMSWeb\Aether\EmailBuilder\Actions\RejectCampaign;
use UAMSWeb\Aether\EmailBuilder\Actions\SendCampaign;
use UAMSWeb\Aether\EmailBuilder\Actions\SetCampaignRecipients;
use UAMSWeb\Aether\EmailBuilder\Compiler\CampaignCompiler;
use UAMSWeb\Aether\EmailBuilder\Dispatch\CampaignDispatcher;
use UAMSWeb\Aether\EmailBuilder\Dispatch\DispatchFailed;
use UAMSWeb\Aether\EmailBuilder\Dispatch\DispatchResult;
use UAMSWeb\Aether\EmailBuilder\Dispatch\LogDispatcher;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Recipient;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Senders;
use UAMSWeb\Aether\EmailBuilder\Dispatch\SendRecord;
use UAMSWeb\Aether\EmailBuilder\Jobs\DispatchCampaignSend;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRules;
use UAMSWeb\Aether\EmailBuilder\Sending\ApprovalStatus;
use UAMSWeb\Aether\EmailBuilder\Sending\SendRefused;
use UAMSWeb\Aether\EmailBuilder\Sending\SendStore;
use UAMSWeb\Aether\EmailBuilder\ServiceProvider;

require_once __DIR__.'/sending-helpers.php';

/**
 * A campaign is approved by someone who did not write it, as it stands, and sending it freezes
 * the approved message onto a send record that a queued job hands to the dispatcher once.
 *
 * @command  vendor/bin/pest tests/Integration/CampaignSendingTest.php
 */
beforeEach(function (): void {
    sendingConfigure();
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

    expect(sendRefusal(fn (): array => sending()->reject($campaign, 'aeb-author', 'No.'))->reasons)->toBe(['You wrote or edited this campaign, so someone else must review it.'])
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
    expect(fn (): array => sending()->reject(sendingCampaign(), 'aeb-approver', '  '))->toThrow(InvalidArgumentException::class, 'Say why the campaign is rejected.');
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

it('reads a saved send time in the application’s timezone, where Statamic saves it', function (string $timezone, string $saved, string $due): void {
    Queue::fake();
    config(['queue.default' => 'database', 'app.timezone' => $timezone]);
    $campaign = sendingCampaign(['send_at' => $saved]);
    sending()->approve($campaign, 'aeb-approver');

    expect(frozenSend(sending()->send($campaign, 'aeb-sender'))->sendAt?->getTimestamp())->toBe(new DateTimeImmutable($due)->getTimestamp());
})->with([
    'central, winter' => ['America/Chicago', '2099-01-01 09:05', '2099-01-01T15:05:00+00:00'],
    'UTC' => ['UTC', '2099-01-01 09:05', '2099-01-01T09:05:00+00:00'],
    'a time naming its own offset' => ['America/Chicago', '2099-01-01T09:05:00+00:00', '2099-01-01T09:05:00+00:00'],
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
    if (! $values instanceof Collection) {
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
