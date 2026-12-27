<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as SendyRequest;
use Illuminate\Support\Facades\Http;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use UAMSWeb\Aether\EmailBuilder\Compiler\CompiledCampaign;
use UAMSWeb\Aether\EmailBuilder\Compiler\CompiledEmail;
use UAMSWeb\Aether\EmailBuilder\Dispatch\CampaignDispatcher;
use UAMSWeb\Aether\EmailBuilder\Dispatch\DispatchFailed;
use UAMSWeb\Aether\EmailBuilder\Dispatch\DispatchState;
use UAMSWeb\Aether\EmailBuilder\Dispatch\LogDispatcher;
use UAMSWeb\Aether\EmailBuilder\Dispatch\RoutingDispatcher;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Sender;
use UAMSWeb\Aether\EmailBuilder\Dispatch\SendRecord;
use UAMSWeb\Aether\EmailBuilder\Dispatch\SendyDispatcher;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Tracking;
use UAMSWeb\Aether\EmailBuilder\MergeTags\MergeTag;
use UAMSWeb\Aether\EmailBuilder\MergeTags\MergeTagRegistry;
use UAMSWeb\Aether\EmailBuilder\ServiceProvider;

/**
 * The dispatchers hand a frozen send record to a sending service: Sendy's create-campaign API, or the log.
 *
 * Nothing here reaches a real Sendy installation: every request goes to a faked HTTP client.
 *
 * @command  vendor/bin/pest tests/Integration/DispatchersTest.php
 */

/**
 * A send record, with the given parts changed.
 *
 * @param  list<string>  $listIds  The list identifiers.
 * @param  array<string, string>  $sharedValues  The shared merge tag values.
 */
function dispatchRecord(string $id = 'send-1', ?CompiledCampaign $message = null, array $listIds = ['LIST-A', 'LIST-B'], ?DateTimeImmutable $sendAt = null, Tracking $tracking = Tracking::Aggregate, array $sharedValues = []): SendRecord
{
    return new SendRecord(
        $id,
        'March news',
        $message ?? new CompiledCampaign(
            'Hello %%merge:first_name%%',
            'From %%merge:site_name%%',
            new CompiledEmail('<p>Hi %%merge:first_name%%, from %%merge:site_name%%.</p><a href="[unsubscribe]">Unsubscribe</a>'),
            "Hi %%merge:first_name%%, from %%merge:site_name%%.\n[unsubscribe]",
        ),
        $listIds,
        new Sender('UAMS News', 'news@example.org', 'replies@example.org'),
        $sendAt,
        $tracking,
        $sharedValues,
    );
}

/**
 * A Sendy dispatcher whose faked Sendy answers every request with one body and status.
 *
 * @param  array<string, string>  $mergeFields  The Sendy field of each per-recipient tag.
 */
function sendyDispatcherAnswering(string $body, int $status = 200, array $mergeFields = ['first_name' => 'FirstName'], string $url = 'https://sendy.example.test', string $key = 'key'): SendyDispatcher
{
    // A fresh factory per answer, so an earlier fake's stub is never the one returned
    Http::swap(new Factory);
    Http::fake(['*' => Http::response($body, $status)]);

    return new SendyDispatcher(app(Factory::class), $url, $key, MergeTagRegistry::withDefaults(), $mergeFields, 'America/Chicago');
}

/**
 * The failure a send raises, failing the test when it raises none.
 *
 * @param  Closure(): mixed  $send  The send.
 */
function dispatchFailure(Closure $send): DispatchFailed
{
    try {
        $send();
    } catch (DispatchFailed $dispatchFailed) {
        return $dispatchFailed;
    }

    throw new RuntimeException('The send raised no DispatchFailed.');
}

/**
 * The one request the faked Sendy received.
 */
function sendyRequest(): SendyRequest
{
    $requests = Http::recorded();
    expect($requests)->toHaveCount(1);

    return $requests[0][0];
}

it('refuses a sender with no name, a name on two lines, or a malformed address', function (string $name, string $email, string $replyTo): void {
    expect(fn (): Sender => new Sender($name, $email, $replyTo))->toThrow(InvalidArgumentException::class);
})->with([
    'no name' => [' ', 'news@example.org', 'replies@example.org'],
    'line break' => ["UAMS\r\nBcc: x@example.org", 'news@example.org', 'replies@example.org'],
    'bad from' => ['UAMS News', 'news', 'replies@example.org'],
    'bad reply-to' => ['UAMS News', 'news@example.org', 'replies'],
]);

it('refuses a send record with no identifier, no list, or an empty list identifier', function (Closure $record): void {
    expect($record)->toThrow(InvalidArgumentException::class);
})->with([
    'no identifier' => [fn (): SendRecord => dispatchRecord(id: ' ')],
    'no list' => [fn (): SendRecord => dispatchRecord(listIds: [])],
    'empty list' => [fn (): SendRecord => dispatchRecord(listIds: ['LIST-A', ' '])],
]);

it('creates and sends the campaign in Sendy with the frozen message, sender and lists, tracking aggregate-only', function (): void {
    $result = sendyDispatcherAnswering('Campaign created and now sending')->dispatch(dispatchRecord(sharedValues: ['site_name' => 'UAMS Health']));

    $request = sendyRequest();
    expect($request->url())->toBe('https://sendy.example.test/api/campaigns/create.php')
        ->and($request->data())->toMatchArray([
            'api_key' => 'key',
            'from_name' => 'UAMS News',
            'from_email' => 'news@example.org',
            'reply_to' => 'replies@example.org',
            'title' => 'March news [send send-1]',
            'subject' => 'Hello [FirstName,fallback=there]',
            'html_text' => '<p>Hi [FirstName,fallback=there], from UAMS Health.</p><a href="[unsubscribe]">Unsubscribe</a>',
            'plain_text' => "Hi [FirstName,fallback=there], from UAMS Health.\n[unsubscribe]",
            'list_ids' => 'LIST-A,LIST-B',
            'track_opens' => '2',
            'track_clicks' => '2',
            'send_campaign' => '1',
        ])
        ->and($request->data())->not->toHaveKeys(['schedule_date_time', 'schedule_timezone', 'brand_id'])
        ->and($result->service)->toBe('Sendy')
        ->and($result->reference)->toBe('March news [send send-1]')
        ->and($result->state)->toBe(DispatchState::Sent)
        ->and($result->recipients)->toBeNull();
});

it('tracks each recipient only when the record asks for it', function (): void {
    sendyDispatcherAnswering('Campaign created and now sending')->dispatch(dispatchRecord(tracking: Tracking::PerRecipient));

    expect(sendyRequest()->data())->toMatchArray(['track_opens' => '1', 'track_clicks' => '1']);
});

it('schedules the campaign in the configured timezone, in the format Sendy reads', function (): void {
    $result = sendyDispatcherAnswering('Campaign scheduled')->dispatch(dispatchRecord(sendAt: new DateTimeImmutable('2027-01-04 15:05:00', new DateTimeZone('UTC'))));

    expect(sendyRequest()->data())->toMatchArray(['schedule_date_time' => 'January 4, 2027 9:05am', 'schedule_timezone' => 'America/Chicago', 'send_campaign' => '1'])
        ->and($result->state)->toBe(DispatchState::Scheduled);
});

it('refuses a scheduled time off a five-minute mark without asking Sendy', function (string $time): void {
    $dispatcher = sendyDispatcherAnswering('Campaign scheduled');

    $failure = dispatchFailure(fn (): mixed => $dispatcher->dispatch(dispatchRecord(sendAt: new DateTimeImmutable($time, new DateTimeZone('UTC')))));
    expect($failure->uncertain)->toBeFalse()->and($failure->getMessage())->toContain('five-minute');
    Http::assertNothingSent();
})->with(['2027-01-04 15:07:00', '2027-01-04 15:05:30']);

it('fills a tag with no Sendy field from the shared values, or its fallback, escaping it in the HTML part only', function (): void {
    sendyDispatcherAnswering('Campaign created and now sending')->dispatch(dispatchRecord(sharedValues: ['site_name' => "R&D <Lab>\r\nX"]));

    $data = sendyRequest()->data();
    expect($data['html_text'])->toContain('from R&amp;D &lt;Lab&gt;')
        ->and($data['plain_text'])->toContain("from R&D <Lab>\r\nX.")
        ->and($data)->not->toHaveKey('preheader');

    sendyDispatcherAnswering('Campaign created and now sending', mergeFields: [])->dispatch(dispatchRecord());
    expect(sendyRequest()->data())->toMatchArray(['subject' => 'Hello there'])
        ->and(sendyRequest()->data()['html_text'])->toContain('<p>Hi there, from us.</p>');
});

it('writes a one-line value in the subject, with its line breaks removed', function (): void {
    $record = dispatchRecord(message: new CompiledCampaign('News from %%merge:site_name%%', '', new CompiledEmail('<p>x</p>'), 'x'), sharedValues: ['site_name' => "UAMS\r\nBcc: x@example.org"]);
    sendyDispatcherAnswering('Campaign created and now sending')->dispatch($record);

    expect(sendyRequest()->data()['subject'])->toBe('News from UAMS Bcc: x@example.org');
});

it("keeps the brackets and comma that end Sendy's tag out of a field name and fallback", function (): void {
    $tags = MergeTagRegistry::withDefaults()->register(new MergeTag('dept', 'Department.', 'Cardiology', 'your [team], here'));
    Http::swap(new Factory);
    Http::fake(['*' => Http::response('Campaign created and now sending')]);
    $record = dispatchRecord(message: new CompiledCampaign('s', '', new CompiledEmail('<p>%%merge:dept%%</p>'), '%%merge:dept%%'));

    new SendyDispatcher(app(Factory::class), 'https://sendy.example.test', 'key', $tags, ['dept' => 'Dept]x'])->dispatch($record);

    expect(sendyRequest()->data()['plain_text'])->toBe('[Dept x,fallback=your  team  here]');
});

it('refuses a message that uses a merge tag no longer registered, without asking Sendy', function (): void {
    $dispatcher = sendyDispatcherAnswering('Campaign created and now sending');
    $record = dispatchRecord(message: new CompiledCampaign('s', '', new CompiledEmail('<p>%%merge:gone%%</p>'), 'x'));

    $failure = dispatchFailure(fn (): mixed => $dispatcher->dispatch($record));
    expect($failure->getMessage())->toContain('gone', 'no longer registered');
    Http::assertNothingSent();
});

it("reads each of Sendy's refusals as refused, naming the service, the record and the answer", function (string $answer): void {
    $failure = dispatchFailure(fn (): mixed => sendyDispatcherAnswering($answer)->dispatch(dispatchRecord()));
    expect($failure->uncertain)->toBeFalse()
        ->and($failure->service)->toBe('Sendy')
        ->and($failure->recordId)->toBe('send-1')
        ->and($failure->answer)->toBe($answer)
        ->and($failure->getMessage())->toContain('Sendy refused it', 'send-1', $answer);
})->with([
    'No data passed',
    'API key not passed',
    'Invalid API key',
    'From name not passed',
    'From email not passed',
    'Reply to email not passed',
    'Subject not passed',
    'HTML not passed',
    'List or segment ID(s) not passed',
    'One or more list IDs are invalid',
    'One or more segment IDs are invalid',
    'List or segment IDs does not belong to a single brand',
    'Brand ID not passed',
    'Unable to create campaign',
]);

it('reads a campaign Sendy only drafted as refused, since nothing was sent', function (): void {
    $failure = dispatchFailure(fn (): mixed => sendyDispatcherAnswering('Campaign created')->dispatch(dispatchRecord()));
    expect($failure->uncertain)->toBeFalse()->and($failure->answer)->toContain('draft', 'March news [send send-1]');
});

it('reads an answer that may follow a created campaign, or no answer, as uncertain', function (string $answer, int $status): void {
    $failure = dispatchFailure(fn (): mixed => sendyDispatcherAnswering($answer, $status)->dispatch(dispatchRecord()));
    expect($failure->uncertain)->toBeTrue()->and($failure->getMessage())->toContain('check the service before trying again');
})->with([
    'create and send failed' => ['Unable to create and send campaign', 200],
    'schedule failed' => ['Unable to schedule campaign', 200],
    'totals failed' => ['Unable to calculate totals', 200],
    'unknown answer' => ['Something else', 200],
    'empty answer' => ['', 200],
    'server error' => ['Campaign created and now sending', 502],
]);

it('reads a client error status as refused', function (): void {
    $failure = dispatchFailure(fn (): mixed => sendyDispatcherAnswering('Forbidden', 403)->dispatch(dispatchRecord()));
    expect($failure->uncertain)->toBeFalse()->and($failure->answer)->toContain('403');
});

it('reads a request Sendy never answered as uncertain', function (): void {
    Http::swap(new Factory);
    Http::fake(['*' => fn (): never => throw new ConnectionException('timed out')]);
    $dispatcher = new SendyDispatcher(app(Factory::class), 'https://sendy.example.test', 'key', MergeTagRegistry::withDefaults());

    $failure = dispatchFailure(fn (): mixed => $dispatcher->dispatch(dispatchRecord()));
    expect($failure->uncertain)->toBeTrue()->and($failure->getPrevious())->toBeInstanceOf(ConnectionException::class);
});

it('refuses a send when no Sendy address or API key is configured, without a request', function (string $url, string $key): void {
    $failure = dispatchFailure(fn (): mixed => sendyDispatcherAnswering('Campaign created and now sending', url: $url, key: $key)->dispatch(dispatchRecord()));
    expect($failure->uncertain)->toBeFalse();
    Http::assertNothingSent();
})->with([['', 'key'], ['https://sendy.example.test', '']]);

it('logs a send by its identifiers, never its message, and keeps the record', function (): void {
    $logger = new class extends AbstractLogger
    {
        /** @var list<array{string, array<mixed>}> */
        public array $lines = [];

        /**
         * Keep a log line.
         *
         * @param  mixed  $level  The level.
         * @param  string|Stringable  $message  The message.
         * @param  array<mixed>  $context  The context.
         */
        public function log($level, string|Stringable $message, array $context = []): void
        {
            $this->lines[] = [(string) $message, $context];
        }
    };
    $dispatcher = new LogDispatcher($logger);
    $record = dispatchRecord();

    $sent = $dispatcher->dispatch($record);
    $scheduled = $dispatcher->dispatch(dispatchRecord(id: 'send-2', sendAt: new DateTimeImmutable('2027-01-04 15:05:00')));

    expect($sent->state)->toBe(DispatchState::Sent)
        ->and($sent->reference)->toBe('log:send-1')
        ->and($scheduled->state)->toBe(DispatchState::Scheduled)
        ->and($dispatcher->dispatched())->toBe([$record, $dispatcher->dispatched()[1]])
        ->and($logger->lines)->toHaveCount(2)
        ->and($logger->lines[0][1])->toMatchArray(['send_record' => 'send-1', 'title' => 'March news', 'lists' => 2, 'tracking' => 'aggregate', 'send_at' => null])
        ->and(json_encode($logger->lines))->not->toContain('%%merge')
        ->not->toContain('news@example.org')
        ->not->toContain('<p>');
});

it('binds the dispatcher the config names, unless the host binds its own', function (): void {
    config()->set('aether-email-builder.sending.dispatcher', 'log');
    expect(app(CampaignDispatcher::class))->toBeInstanceOf(LogDispatcher::class);

    config()->set('aether-email-builder.sending.dispatcher', 'sendy');
    expect(app(CampaignDispatcher::class))->toBeInstanceOf(RoutingDispatcher::class)
        ->and(app(CampaignDispatcher::class)->service())->toBe('Sendy');

    config()->set('aether-email-builder.sending.dispatcher', 'mailchimp');
    expect(fn (): mixed => app(CampaignDispatcher::class))->toThrow(InvalidArgumentException::class, '`sendy` or `log`');

    $own = new LogDispatcher(new NullLogger);
    app()->instance(CampaignDispatcher::class, $own);
    new ServiceProvider(app())->register();
    expect(app(CampaignDispatcher::class))->toBe($own);
});

it('refuses a Sendy merge field map or timezone not shaped as the config file describes', function (string $key, mixed $value): void {
    config()->set('aether-email-builder.sending.dispatcher', 'sendy');
    config()->set("aether-email-builder.sending.{$key}", $value);

    expect(fn (): mixed => app(CampaignDispatcher::class))->toThrow(InvalidArgumentException::class, $key);
})->with([
    'not a map' => ['sendy_merge_fields', 'FirstName'],
    'empty field' => ['sendy_merge_fields', ['first_name' => ' ']],
    'numeric handle' => ['sendy_merge_fields', ['FirstName']],
    'unknown timezone' => ['sendy_timezone', 'Mars/Olympus'],
    'not text' => ['sendy_timezone', 5],
]);
