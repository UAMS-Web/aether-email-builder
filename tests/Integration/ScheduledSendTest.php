<?php

declare(strict_types=1);

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Psr\Log\NullLogger;
use Statamic\Contracts\Entries\EntryRepository;
use Statamic\Entries\Collection as CollectionObject;
use Statamic\Entries\Entry as EntryObject;
use Statamic\Facades\Blink;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\User;
use UAMSWeb\Aether\EmailBuilder\Actions\ApproveCampaign;
use UAMSWeb\Aether\EmailBuilder\Actions\CancelScheduledSend;
use UAMSWeb\Aether\EmailBuilder\Actions\RejectCampaign;
use UAMSWeb\Aether\EmailBuilder\Actions\SendCampaign;
use UAMSWeb\Aether\EmailBuilder\Compiler\CampaignCompiler;
use UAMSWeb\Aether\EmailBuilder\Dispatch\CampaignDispatcher;
use UAMSWeb\Aether\EmailBuilder\Dispatch\DispatchFailed;
use UAMSWeb\Aether\EmailBuilder\Dispatch\DispatchResult;
use UAMSWeb\Aether\EmailBuilder\Dispatch\LogDispatcher;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Sender;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Senders;
use UAMSWeb\Aether\EmailBuilder\Dispatch\SendRecord;
use UAMSWeb\Aether\EmailBuilder\Jobs\DispatchCampaignSend;
use UAMSWeb\Aether\EmailBuilder\Lists\CampaignList;
use UAMSWeb\Aether\EmailBuilder\Mail\StoppedSendMail;
use UAMSWeb\Aether\EmailBuilder\Mail\UncertainSendMail;
use UAMSWeb\Aether\EmailBuilder\Preflight\Finding;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightCampaign;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRule;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRules;
use UAMSWeb\Aether\EmailBuilder\Sending\Approval;
use UAMSWeb\Aether\EmailBuilder\Sending\ApprovalStatus;
use UAMSWeb\Aether\EmailBuilder\Sending\CampaignSending;
use UAMSWeb\Aether\EmailBuilder\Sending\SendStore;
use UAMSWeb\Aether\EmailBuilder\ServiceProvider;

require_once __DIR__.'/sending-helpers.php';

/**
 * A scheduled send is checked again when it is due, can be canceled before then, and emails whoever
 * scheduled it when it is stopped or may have gone out.
 *
 * @command  vendor/bin/pest tests/Integration/ScheduledSendTest.php
 */
beforeEach(function (): void {
    sendingConfigure();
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
    [$campaign, $id] = scheduledSend();
    $later = new Approval(ApprovalStatus::Rejected, 'aeb-approver', new DateTimeImmutable, 'Wrong date.', '');
    app(SendStore::class)->decide(campaignKey($campaign), $later);

    sending()->cancel($campaign, 'aeb-sender');

    expect(sending()->status($campaign))->toBe(ApprovalStatus::Rejected)
        ->and(app(SendStore::class)->outcome($id)['state'] ?? null)->toBe('canceled');
});

it('cancels every waiting send of a campaign that is rejected, says so, and emails whoever scheduled it why', function (): void {
    [$campaign, $first] = scheduledSend();
    sending()->approve($campaign, 'aeb-approver');
    $second = sending()->send($campaign, 'aeb-sender');
    Mail::fake();
    $user = sendingUser('aeb-sender', []);
    User::partialMock()->shouldReceive('find')->with('aeb-sender')->andReturn($user);
    test()->actingAs(sendingUser('aeb-approver', [ApproveCampaign::PERMISSION]));

    $message = (new RejectCampaign)->run(collect([$campaign]), ['reason' => 'Wrong date.']);

    expect($message)->toBe('Campaign rejected. Its 2 waiting sends were canceled.')
        ->and(array_map(static fn (string $id): mixed => app(SendStore::class)->outcome($id)['state'] ?? null, [$first, $second]))->toBe(['canceled', 'canceled'])
        ->and(sending()->status($campaign))->toBe(ApprovalStatus::Rejected)
        ->and(sending()->waitingSends($campaign))->toBe([]);
    Mail::assertQueuedCount(2);
    Mail::assertQueued(StoppedSendMail::class, fn (StoppedSendMail $mail): bool => $mail->hasTo('aeb-sender@example.test') && str_contains($mail->textPart(), '- It was rejected: Wrong date.'));
});

it('rejects a campaign whose send has started, and says that the send may still go out', function (bool $scheduled, string $state): void {
    Queue::fake();
    if ($scheduled) {
        [$campaign, $id] = scheduledSend();
    } else {
        $campaign = sendingCampaign();
        sending()->approve($campaign, 'aeb-approver');
        $id = sending()->send($campaign, 'aeb-sender');
    }

    $held = Cache::lock(DispatchCampaignSend::lockName($id), 600);
    $held->get();
    if ($state === 'dispatching') {
        app(SendStore::class)->dispatching($id);
    }

    test()->actingAs(sendingUser('aeb-approver', [ApproveCampaign::PERMISSION]));

    $message = (new RejectCampaign)->run(collect([$campaign]), ['reason' => 'Wrong date.']);
    $held->release();

    expect($message)->toBe('Campaign rejected. A send of it had already started, so it may still go out.')
        ->and(sending()->status($campaign))->toBe(ApprovalStatus::Rejected)
        ->and(app(SendStore::class)->outcome($id)['state'] ?? null)->toBe($state);
})->with(['scheduled' => true, 'sent at once' => false])->with(['held by its job' => 'frozen', 'being handed over' => 'dispatching']);

it('cancels a campaign sent at once that still waits in the queue when it is rejected, and says nothing of one that ended', function (): void {
    Queue::fake();
    test()->actingAs(sendingUser('aeb-approver', [ApproveCampaign::PERMISSION]));
    $reject = static fn (EntryObject $campaign): string => (new RejectCampaign)->run(collect([$campaign]), ['reason' => 'Wrong date.']);
    [$waiting, $ended] = [sendingCampaign(), sendingCampaign()];
    $ids = [];
    foreach ([$waiting, $ended] as $campaign) {
        sending()->approve($campaign, 'aeb-approver');
        $ids[] = sending()->send($campaign, 'aeb-sender');
    }

    new DispatchCampaignSend($ids[1])->handle(app(SendStore::class), recordingDispatcher(), sending());

    expect($reject($waiting))->toBe('Campaign rejected. Its waiting send was canceled.')
        ->and(app(SendStore::class)->outcome($ids[0])['state'] ?? null)->toBe('canceled')
        ->and($reject($ended))->toBe('Campaign rejected.');
});

it('says in the reject dialog that a scheduled send is canceled as well, and nothing when none waits', function (): void {
    [$campaign] = scheduledSend();
    $dialog = static function (EntryObject $entry): string {
        $action = new RejectCampaign;
        $action->items(collect([$entry]));

        return $action->warningText();
    };

    expect([$dialog($campaign), $dialog(sendingCampaign())])->toBe(['This also cancels its scheduled send.', '']);
});

it('refuses to reject a campaign while it is being sent, and frees it after a rejection', function (): void {
    $campaign = sendingCampaign();
    $name = 'aether-email-builder:campaign-send:'.campaignKey($campaign);
    $held = Cache::lock($name, 600);
    $held->get();

    $refusal = sendRefusal(fn (): array => sending()->reject($campaign, 'aeb-approver', 'Wrong date.'));
    $held->release();

    expect($refusal->reasons)->toBe(['A send of this campaign is in progress. Try again in a moment.'])
        ->and(sending()->status($campaign))->toBe(ApprovalStatus::Pending)
        ->and(sending()->reject($campaign, 'aeb-approver', 'Wrong date.'))->toBe(['canceled' => 0, 'started' => 0])
        ->and(Cache::lock($name, 5)->get())->toBeTrue();
});

it('does not dispatch a due send whose campaign was rejected after it was sent', function (): void {
    [$campaign, $id] = scheduledSend();
    app(SendStore::class)->decide(campaignKey($campaign), new Approval(ApprovalStatus::Rejected, 'aeb-approver', new DateTimeImmutable, 'Wrong date.', ''));
    test()->travel(2)->days();
    $dispatcher = recordingDispatcher();

    $rules = array_map(static fn (Finding $finding): string => $finding->rule, sending()->dueBlockers($id, frozenSend($id)));
    new DispatchCampaignSend($id)->handle(app(SendStore::class), $dispatcher, sending());

    expect($rules)->toBe([CampaignSending::REJECTED])
        ->and($dispatcher->dispatched())->toBe([])
        ->and(app(SendStore::class)->outcome($id)['state'] ?? null)->toBe('blocked');
});

it('says in the send dialog how many earlier sends are still waiting, and nothing when none is', function (): void {
    [$campaign] = scheduledSend();
    $dialog = static function () use ($campaign): string {
        $action = new SendCampaign;
        $action->items(collect([$campaign]));

        return $action->warningText();
    };

    sending()->approve($campaign, 'aeb-approver');
    $one = $dialog();
    sending()->send($campaign, 'aeb-sender');
    $two = $dialog();
    sending()->cancel($campaign, 'aeb-sender');

    expect($one)->toStartWith('An earlier send of this campaign is still waiting for its time, and it will go out as well. To replace it, run Cancel scheduled send first. This holds the campaign')
        ->and($two)->toStartWith('2 earlier sends of this campaign are still waiting for their time, and they will go out as well.')
        ->and($dialog())->not->toContain('waiting for');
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

it('emails whoever sent a campaign at once when it is stopped, without calling it scheduled', function (): void {
    Mail::fake();
    Queue::fake();
    $user = sendingUser('aeb-sender', []);
    User::partialMock()->shouldReceive('find')->with('aeb-sender')->andReturn($user);
    $campaign = sendingCampaign();
    sending()->approve($campaign, 'aeb-approver');
    $id = sending()->send($campaign, 'aeb-sender');

    new DispatchCampaignSend($id)->handle(app(SendStore::class), failingDispatcher(false), sending());

    Mail::assertQueuedCount(1);
    Mail::assertQueued(StoppedSendMail::class, fn (StoppedSendMail $mail): bool => $mail->hasTo('aeb-sender@example.test')
        && str_starts_with($mail->textPart(), 'You sent the campaign "')
        && str_contains($mail->textPart(), 'it was stopped before it went out. It was sent to nobody.')
        && str_contains($mail->textPart(), 'Sendy refused it: Invalid API key')
        && ! str_contains($mail->textPart(), 'was due to go out'));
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
    $log->shouldHaveReceived($level)->withArgs(fn (string $message, array $context = []): bool => str_contains($message, 'a campaign send was stopped') && ($context['send_record'] ?? null) === $id)->once();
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

it('emails whoever sent a campaign at once when it may have gone out, without calling it scheduled', function (string $case): void {
    Mail::fake();
    Queue::fake();
    $user = sendingUser('aeb-sender', []);
    User::partialMock()->shouldReceive('find')->with('aeb-sender')->andReturn($user);
    $campaign = sendingCampaign();
    sending()->approve($campaign, 'aeb-approver');
    $id = sending()->send($campaign, 'aeb-sender');

    endUncertain($case, $id);

    Mail::assertQueuedCount(1);
    Mail::assertQueued(UncertainSendMail::class, fn (UncertainSendMail $mail): bool => $mail->hasTo('aeb-sender@example.test')
        && str_starts_with($mail->textPart(), 'You sent the campaign "')
        && str_contains($mail->textPart(), 'but this site could not confirm that it went out.')
        && ! str_contains($mail->textPart(), 'was due to go out'));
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
    $log->shouldHaveReceived('error')->withArgs(fn (string $message, array $context = []): bool => str_contains($message, 'a campaign send may have gone out could not be sent') && ($context['send_record'] ?? null) === $id)->once();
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
