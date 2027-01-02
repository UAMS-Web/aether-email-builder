<?php

declare(strict_types=1);

use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\PendingMail;
use Illuminate\Mail\SentMessage;
use Illuminate\Support\Facades\Queue;
use Psr\Log\NullLogger;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use UAMSWeb\Aether\EmailBuilder\Compiler\CompiledCampaign;
use UAMSWeb\Aether\EmailBuilder\Compiler\CompiledEmail;
use UAMSWeb\Aether\EmailBuilder\Dispatch\CampaignDispatcher;
use UAMSWeb\Aether\EmailBuilder\Dispatch\DispatchFailed;
use UAMSWeb\Aether\EmailBuilder\Dispatch\LogDispatcher;
use UAMSWeb\Aether\EmailBuilder\Dispatch\MailerDispatcher;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Recipient;
use UAMSWeb\Aether\EmailBuilder\Dispatch\RoutingDispatcher;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Sender;
use UAMSWeb\Aether\EmailBuilder\Dispatch\SendRecord;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Suppression;
use UAMSWeb\Aether\EmailBuilder\Dispatch\UnsubscribeLinks;
use UAMSWeb\Aether\EmailBuilder\Jobs\DispatchCampaignSend;
use UAMSWeb\Aether\EmailBuilder\Jobs\SendCampaignBatch;
use UAMSWeb\Aether\EmailBuilder\MergeTags\MergeTagRegistry;
use UAMSWeb\Aether\EmailBuilder\Sending\SendStore;

require_once __DIR__.'/sending-helpers.php';

/**
 * A one-off send goes out a batch at a time, each batch by a job of its own. A batch whose job dies
 * is recorded as `uncertain` with the recipients who may have been missed and is never sent again,
 * while the batches after it still go out.
 *
 * @command  vendor/bin/pest tests/Integration/BatchedSendTest.php
 */
beforeEach(function (): void {
    sendingConfigure();
    Queue::fake();
});

/**
 * Unsubscribe links that name the recipient.
 */
final class BatchLinks implements UnsubscribeLinks
{
    /**
     * {@inheritDoc}
     */
    public function link(Recipient $recipient, SendRecord $record): string
    {
        return 'https://example.test/unsubscribe?to='.rawurlencode($recipient->email);
    }
}

/**
 * A suppression check that drops the given addresses.
 */
final class BatchSuppression implements Suppression
{
    /**
     * The check.
     *
     * @param  list<string>  $dropped  The addresses to drop.
     */
    public function __construct(private readonly array $dropped = []) {}

    /**
     * {@inheritDoc}
     */
    public function keep(array $recipients, string $site): array
    {
        return array_values(array_filter($recipients, fn (Recipient $recipient): bool => ! in_array($recipient->email, $this->dropped, true)));
    }
}

/**
 * The address of the nth recipient, counting from one.
 *
 * @param  int  $number  The recipient's place in the send.
 */
function batchAddress(int $number): string
{
    return sprintf('r%03d@example.org', $number);
}

/**
 * Freeze a one-off send to a number of recipients, mark it as being dispatched and start its batches.
 *
 * @param  int  $count  How many recipients it has.
 * @return string The send's identifier.
 */
function batchFrozenSend(int $count): string
{
    $recipients = array_map(static fn (int $number): Recipient => new Recipient(batchAddress($number), 'Ava L. Example'), range(1, $count));
    $record = new SendRecord(
        'send-batch',
        'Clinic hours',
        new CompiledCampaign('Hello', 'Preheader', new CompiledEmail('<p>Hi %%merge:first_name%%</p><a href="[unsubscribe]">Unsubscribe</a>'), "Hi\nUnsubscribe: [unsubscribe]"),
        [],
        new Sender('UAMS Clinic', 'clinic@example.org', 'pat.author@example.org'),
        recipients: $recipients,
        site: 'default',
    );
    $store = app(SendStore::class);
    $store->freeze($record, 'aeb-batch-campaign', 'default', 'aeb-sender', 'aeb-approver');
    $store->dispatching($record->id);
    $store->startBatches($record->id, (int) ceil($count / MailerDispatcher::BATCH_SIZE), MailerDispatcher::BATCH_SIZE);

    return $record->id;
}

/**
 * A mailer that records the addresses it is handed and takes, and throws the given failure for an address.
 */
final class BatchTestMailer implements Mailer
{
    /**
     * The addresses it was handed, in order.
     *
     * @var list<string>
     */
    public array $attempted = [];

    /**
     * The addresses it took, in order.
     *
     * @var list<string>
     */
    public array $taken = [];

    /**
     * The mailer.
     *
     * @param  array<string, Throwable>  $failures  The failure to throw for each address that fails.
     */
    public function __construct(private readonly array $failures = []) {}

    /**
     * {@inheritDoc}
     */
    public function to($users): PendingMail
    {
        throw new LogicException('Not used.');
    }

    /**
     * {@inheritDoc}
     */
    public function cc($users): PendingMail
    {
        throw new LogicException('Not used.');
    }

    /**
     * {@inheritDoc}
     */
    public function bcc($users): PendingMail
    {
        throw new LogicException('Not used.');
    }

    /**
     * {@inheritDoc}
     */
    public function raw($text, $callback): ?SentMessage
    {
        throw new LogicException('Not used.');
    }

    /**
     * {@inheritDoc}
     *
     * @param  mixed  $view  The mailable.
     * @param  array<string, mixed>  $data  Unused.
     */
    public function send($view, array $data = [], $callback = null): ?SentMessage
    {
        if (! $view instanceof Mailable) {
            throw new LogicException('A mailable was expected.');
        }

        $first = $view->to[0] ?? null;
        $address = is_array($first) && is_string($first['address'] ?? null) ? $first['address'] : throw new LogicException('The message has no recipient.');
        $this->attempted[] = $address;
        if (isset($this->failures[$address])) {
            throw $this->failures[$address];
        }

        $this->taken[] = $address;

        return null;
    }

    /**
     * {@inheritDoc}
     *
     * @param  mixed  $mailable  The mailable.
     * @param  array<string, mixed>  $data  Unused.
     */
    public function sendNow($mailable, array $data = [], $callback = null): ?SentMessage
    {
        return $this->send($mailable, $data, $callback);
    }
}

/**
 * Make the mailer dispatcher the configured one, on a mailer that records what it is given.
 *
 * @param  array<string, Throwable>  $failures  The failure to throw for each address that fails.
 * @param  list<string>  $dropped  The addresses the suppression check drops.
 */
function batchMailer(array $failures = [], array $dropped = []): BatchTestMailer
{
    $mailer = new BatchTestMailer($failures);
    app()->instance(CampaignDispatcher::class, new MailerDispatcher($mailer, app(MergeTagRegistry::class), new BatchLinks, '[unsubscribe]', new BatchSuppression($dropped)));

    return $mailer;
}

/**
 * A send's outcome, with every count and list present.
 *
 * @param  string  $id  The send's identifier.
 * @return array{state: string, recipients: int, rejected: int, suppressed: int, missed: list<string>, answer: string}
 */
function batchOutcome(string $id): array
{
    $outcome = app(SendStore::class)->outcome($id) ?? throw new RuntimeException('The send has no outcome.');
    $missed = is_array($outcome['missed'] ?? null) ? $outcome['missed'] : [];

    return [
        'state' => is_string($outcome['state'] ?? null) ? $outcome['state'] : '',
        'recipients' => is_int($outcome['recipients'] ?? null) ? $outcome['recipients'] : 0,
        'rejected' => is_int($outcome['rejected'] ?? null) ? $outcome['rejected'] : 0,
        'suppressed' => is_int($outcome['suppressed'] ?? null) ? $outcome['suppressed'] : 0,
        'missed' => array_values(array_filter(array_map(static fn (mixed $row): mixed => is_array($row) ? ($row['email'] ?? null) : null, $missed), is_string(...))),
        'answer' => is_string($outcome['answer'] ?? null) ? $outcome['answer'] : '',
    ];
}

/**
 * How a send's batch stands, or nothing when it has not begun.
 *
 * @param  string  $id  The send's identifier.
 * @param  int  $batch  The batch's position.
 */
function batchState(string $id, int $batch): ?string
{
    return app(SendStore::class)->batches($id)['items'][$batch]['state'] ?? null;
}

/**
 * Run one batch's job.
 *
 * @param  string  $id  The send's identifier.
 * @param  int  $batch  The batch's position.
 */
function batchRun(string $id, int $batch): void
{
    new SendCampaignBatch($id, $batch)->handle(app(SendStore::class), app(CampaignDispatcher::class));
}

it('sends a one-off larger than one batch by several jobs, and every recipient gets one message', function (): void {
    // Freeze 120 recipients, which is three batches, and run each batch's job in turn
    $id = batchFrozenSend(120);
    $log = batchMailer();
    batchRun($id, 0);

    // Expect the next batch to be queued, and only once the first has ended
    Queue::assertPushed(SendCampaignBatch::class, 1);
    Queue::assertPushed(SendCampaignBatch::class, fn (SendCampaignBatch $job): bool => $job->batch === 1);
    expect(batchOutcome($id)['state'])->toBe('dispatching');

    batchRun($id, 1);
    batchRun($id, 2);

    // Expect each recipient mailed once, the last batch to queue nothing, and the counts to add up
    Queue::assertPushed(SendCampaignBatch::class, 2);
    $outcome = batchOutcome($id);
    expect($log->taken)->toBe(array_map(batchAddress(...), range(1, 120)))
        ->and($outcome['state'])->toBe('sent')
        ->and($outcome['recipients'])->toBe(120)
        ->and($outcome['rejected'])->toBe(0)
        ->and($outcome['suppressed'])->toBe(0);
});

it('adds the rejected and suppressed recipients of every batch into the send record', function (): void {
    // Have the mail server refuse two mailboxes in different batches and opt three recipients out
    $id = batchFrozenSend(120);
    $refused = new UnexpectedResponseException('Mailbox unavailable', 550);
    $log = batchMailer([batchAddress(5) => $refused, batchAddress(110) => $refused], [batchAddress(6), batchAddress(60), batchAddress(61)]);
    foreach ([0, 1, 2] as $batch) {
        batchRun($id, $batch);
    }

    // Expect the counts to be the sums of the three batches
    $outcome = batchOutcome($id);
    expect($outcome['state'])->toBe('sent')
        ->and($outcome['recipients'])->toBe(115)
        ->and($outcome['rejected'])->toBe(2)
        ->and($outcome['suppressed'])->toBe(3)
        ->and(count($log->taken))->toBe(115);
});

it('keeps the pasted addresses until the last batch has ended, then removes them', function (): void {
    // Run the first two of three batches
    $id = batchFrozenSend(120);
    batchMailer();
    batchRun($id, 0);
    batchRun($id, 1);

    // Expect the addresses kept, since the send has no outcome yet
    expect(app(SendStore::class)->record($id)?->recipients)->toHaveCount(120);

    // Run the last batch, and expect the addresses reduced to a count and hash
    batchRun($id, 2);
    expect(app(SendStore::class)->record($id))->toBeNull();
});

it('records a batch the mailer stops partway as uncertain, with who may have been missed, and still sends the batches after it', function (): void {
    // Have the mail server drop the connection on the seventh message of the second batch
    $id = batchFrozenSend(120);
    $log = batchMailer([batchAddress(57) => new TransportException('Connection lost')]);
    foreach ([0, 1, 2] as $batch) {
        batchRun($id, $batch);
    }

    // Expect the third batch to have gone, the second to have sent six and the rest of it to be listed as missed
    $outcome = batchOutcome($id);
    expect($outcome['state'])->toBe('uncertain')
        ->and($outcome['recipients'])->toBe(76)
        ->and($outcome['missed'])->toBe(array_map(batchAddress(...), range(57, 100)))
        ->and($log->taken)->toBe([...array_map(batchAddress(...), range(1, 56)), ...array_map(batchAddress(...), range(101, 120))])
        ->and($log->attempted)->toContain(batchAddress(120))
        ->and(app(SendStore::class)->record($id))->toBeNull();
});

it('records a batch whose job died as uncertain, never sends it again and still goes on to the next', function (): void {
    // Have the second batch's job die on its first message
    $id = batchFrozenSend(120);
    $log = batchMailer([batchAddress(51) => new LogicException('The worker died.')]);
    batchRun($id, 0);
    expect(fn () => batchRun($id, 1))->toThrow(LogicException::class);

    // Let the queue fail the job, which it does after its one try
    new SendCampaignBatch($id, 1)->failed(new LogicException('The worker died.'));

    // Expect the third batch queued, and the second recorded with everyone in it as possibly missed
    Queue::assertPushed(SendCampaignBatch::class, fn (SendCampaignBatch $job): bool => $job->batch === 2);
    expect(batchState($id, 1))->toBe('uncertain');

    // Run the job for that batch again, and expect it to send nothing and not queue the next batch a second time
    $attempts = count($log->attempted);
    batchRun($id, 1);
    expect(count($log->attempted))->toBe($attempts);
    Queue::assertPushed(SendCampaignBatch::class, fn (SendCampaignBatch $job): bool => $job->batch === 2);
    Queue::assertPushed(SendCampaignBatch::class, 2);

    // Finish the send, and expect the whole second batch listed as possibly missed and the third sent
    batchRun($id, 2);
    $outcome = batchOutcome($id);
    expect($outcome['state'])->toBe('uncertain')
        ->and($outcome['recipients'])->toBe(70)
        ->and($outcome['missed'])->toBe(array_map(batchAddress(...), range(51, 100)))
        ->and(in_array(batchAddress(51), $log->taken, true))->toBeFalse();
});

it('does not send a batch a second time when its job runs again without having finished', function (): void {
    // Mark the second batch as begun, as a run that died before it ended would have left it
    $id = batchFrozenSend(120);
    $log = batchMailer();
    batchRun($id, 0);
    app(SendStore::class)->beginBatch($id, 1);

    // Run its job again, and expect nothing sent, the batch uncertain and the third queued
    batchRun($id, 1);
    expect($log->attempted)->toBe(array_map(batchAddress(...), range(1, 50)))
        ->and(batchState($id, 1))->toBe('uncertain');
    Queue::assertPushed(SendCampaignBatch::class, fn (SendCampaignBatch $job): bool => $job->batch === 2);
});

it('leaves a batch that already ended as it ended when a late failure arrives', function (): void {
    // Run the only batch to its end
    $id = batchFrozenSend(10);
    batchMailer();
    batchRun($id, 0);

    // Fail its job late, and expect the send to keep its outcome
    new SendCampaignBatch($id, 0)->failed(new RuntimeException('Late.'));
    expect(batchOutcome($id)['state'])->toBe('sent');
});

it('records a batch whose opt-out check cannot be made as sent to nobody and goes on', function (): void {
    // Have the suppression check fail for the second batch only
    $id = batchFrozenSend(120);
    $log = new BatchTestMailer;
    app()->instance(CampaignDispatcher::class, new MailerDispatcher(
        $log,
        app(MergeTagRegistry::class),
        new BatchLinks,
        '[unsubscribe]',
        new class implements Suppression
        {
            /**
             * {@inheritDoc}
             */
            public function keep(array $recipients, string $site): array
            {
                if ($recipients[0]->email === batchAddress(51)) {
                    throw new RuntimeException('Sendy could not be asked.');
                }

                return $recipients;
            }
        },
    ));
    foreach ([0, 1, 2] as $batch) {
        batchRun($id, $batch);
    }

    // Expect the second batch refused with all of it listed as missed, and the others sent
    $outcome = batchOutcome($id);
    expect($outcome['state'])->toBe('uncertain')
        ->and($outcome['recipients'])->toBe(70)
        ->and($outcome['missed'])->toBe(array_map(batchAddress(...), range(51, 100)))
        ->and($outcome['answer'])->toContain('1 of 3 batches')
        ->and($log->attempted)->not->toContain(batchAddress(51));
});

it('ends the send as refused when nobody was sent to', function (): void {
    // Opt every recipient out
    $id = batchFrozenSend(10);
    batchMailer([], array_map(batchAddress(...), range(1, 10)));
    batchRun($id, 0);

    // Expect the send refused, and its addresses removed
    expect(batchOutcome($id)['state'])->toBe('refused')
        ->and(app(SendStore::class)->record($id))->toBeNull();
});

it('ends the remaining batches as unsent when the queue refuses the next one', function (): void {
    // Have the queue refuse every job
    $id = batchFrozenSend(120);
    $log = batchMailer();
    $refusing = Mockery::mock(BusDispatcher::class);
    $refusing->shouldReceive('dispatch')->andThrow(new RuntimeException('The queue is down.'));
    app()->instance(BusDispatcher::class, $refusing);
    batchRun($id, 0);

    // Expect the second and third batches recorded as not sent, and the send given its outcome
    $outcome = batchOutcome($id);
    expect($outcome['state'])->toBe('uncertain')
        ->and($outcome['recipients'])->toBe(50)
        ->and($outcome['missed'])->toBe(array_map(batchAddress(...), range(51, 120)))
        ->and(count($log->taken))->toBe(50);
});

it('refuses the whole send before any batch goes when a message cannot be filled', function (): void {
    // Freeze a send whose message holds a merge tag nobody fills
    $dispatcher = new MailerDispatcher(new BatchTestMailer, app(MergeTagRegistry::class), new BatchLinks, '[unsubscribe]', new BatchSuppression);
    $record = new SendRecord(
        'send-unfilled',
        'Clinic hours',
        new CompiledCampaign('Hello %%merge:no_such_tag%%', 'Preheader', new CompiledEmail('<p>Hi</p>'), 'Hi'),
        [],
        new Sender('UAMS Clinic', 'clinic@example.org', 'pat.author@example.org'),
        recipients: [new Recipient('pat@example.org')],
    );

    // Expect a refusal, which nothing was sent for
    expect(fn () => $dispatcher->check($record))->toThrow(DispatchFailed::class, 'refused it, and nothing was sent');
});

it('queues the first batch from the send job once the send is checked, and sends nothing itself', function (): void {
    // Send a campaign to 120 pasted addresses, and hand its job a dispatcher that batches
    $campaign = sendingCampaign(['audience' => 'addresses', 'lists' => []]);
    sending()->setRecipients($campaign, implode("\n", array_map(batchAddress(...), range(1, 120))), 'aeb-author');
    sending()->approve($campaign, 'aeb-approver');

    $id = sending()->send($campaign, 'aeb-sender');
    $log = batchMailer();
    new DispatchCampaignSend($id)->handle(app(SendStore::class), app(CampaignDispatcher::class), sending());

    // Expect the first batch queued, three batches recorded, nobody mailed yet and the addresses kept
    Queue::assertPushed(SendCampaignBatch::class, fn (SendCampaignBatch $job): bool => $job->sendId === $id && $job->batch === 0);
    expect(app(SendStore::class)->batches($id)['count'] ?? null)->toBe(3)
        ->and($log->attempted)->toBe([])
        ->and(batchOutcome($id)['state'])->toBe('dispatching')
        ->and(app(SendStore::class)->record($id)?->recipients)->toHaveCount(120);
});

it('batches a one-off through a routing dispatcher but sends a send to lists whole', function (): void {
    // Route a one-off to the mailer and lists to another dispatcher
    $dispatcher = new RoutingDispatcher(new LogDispatcher(new NullLogger), new MailerDispatcher(new BatchTestMailer, app(MergeTagRegistry::class), new BatchLinks, '[unsubscribe]', new BatchSuppression));
    $oneOff = new SendRecord('one-off', 'x', new CompiledCampaign('s', 'p', new CompiledEmail('h'), 't'), [], new Sender('n', 'clinic@example.org', 'pat.author@example.org'), recipients: [new Recipient('pat@example.org')]);
    $lists = new SendRecord('lists', 'x', new CompiledCampaign('s', 'p', new CompiledEmail('h'), 't'), ['LIST-A'], new Sender('n', 'clinic@example.org', 'pat.author@example.org'));

    // Expect the mailer for the one-off and no batching for the lists
    expect($dispatcher->batched($oneOff))->toBeInstanceOf(MailerDispatcher::class)
        ->and($dispatcher->batched($lists))->toBeNull();
});

it('does not let a late failure of the send job change a send whose batches have begun', function (): void {
    // Begin the first batch, then fail the send job late
    $id = batchFrozenSend(120);
    app(SendStore::class)->beginBatch($id, 0);
    new DispatchCampaignSend($id)->failed(new RuntimeException('Late.'));

    // Expect the send still being dispatched, with its addresses kept
    expect(batchOutcome($id)['state'])->toBe('dispatching')
        ->and(app(SendStore::class)->record($id)?->recipients)->toHaveCount(120);
});
