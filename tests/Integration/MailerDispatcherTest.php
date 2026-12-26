<?php

declare(strict_types=1);

use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Http\Client\Factory;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\PendingMail;
use Illuminate\Mail\SentMessage;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use UAMSWeb\Aether\EmailBuilder\Compiler\CompiledCampaign;
use UAMSWeb\Aether\EmailBuilder\Compiler\CompiledEmail;
use UAMSWeb\Aether\EmailBuilder\Dispatch\DispatchFailed;
use UAMSWeb\Aether\EmailBuilder\Dispatch\DispatchState;
use UAMSWeb\Aether\EmailBuilder\Dispatch\MailerDispatcher;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Recipient;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Sender;
use UAMSWeb\Aether\EmailBuilder\Dispatch\SendRecord;
use UAMSWeb\Aether\EmailBuilder\Dispatch\SendyDispatcher;
use UAMSWeb\Aether\EmailBuilder\Dispatch\UnsubscribeLinks;
use UAMSWeb\Aether\EmailBuilder\Mail\CampaignMail;
use UAMSWeb\Aether\EmailBuilder\MergeTags\MergeTagRegistry;

/**
 * A one-off send goes through the site's mailer: one message to each recipient, filled for them,
 * with their own unsubscribe link, from the approved sender.
 *
 * @command  vendor/bin/pest tests/Integration/MailerDispatcherTest.php
 */

/**
 * Unsubscribe links that name the recipient and the send, so a test can tell them apart.
 */
final class NamedUnsubscribeLinks implements UnsubscribeLinks
{
    /**
     * {@inheritDoc}
     */
    public function link(Recipient $recipient, SendRecord $record): string
    {
        return 'https://example.test/unsubscribe?send='.$record->id.'&to='.rawurlencode($recipient->email);
    }
}

/**
 * A mailer that fails on a given message, counting from one, and otherwise sends nothing.
 */
final class FailingMailer implements Mailer
{
    /**
     * How many messages were handed over before the failure.
     */
    public int $sent = 0;

    /**
     * The mailer.
     *
     * @param  int  $failOn  The message that fails.
     */
    public function __construct(private readonly int $failOn) {}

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
        if ($this->sent + 1 === $this->failOn) {
            throw new TransportException('Connection to mail.example.test refused.');
        }

        $this->sent++;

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
 * A one-off send record to the given recipients.
 *
 * @param  list<Recipient>  $recipients  The recipients.
 * @param  list<string>  $listIds  Lists, which a one-off send has none of.
 */
function oneOffRecord(array $recipients, array $listIds = []): SendRecord
{
    return new SendRecord(
        'send-9',
        'Clinic hours',
        new CompiledCampaign(
            'Hello %%merge:first_name%%',
            'From %%merge:site_name%%',
            new CompiledEmail('<p>Hi %%merge:first_name%%, from %%merge:site_name%%.</p><a href="[unsubscribe]">Unsubscribe</a>'),
            "Hi %%merge:first_name%%, from %%merge:site_name%%.\nUnsubscribe: [unsubscribe]",
        ),
        $listIds,
        new Sender('UAMS Clinic', 'clinic@example.org', 'pat.author@example.org'),
        sharedValues: ['site_name' => 'UAMS Health'],
        recipients: $recipients,
    );
}

/**
 * The mailer dispatcher, on the given mailer or the site's.
 *
 * @param  Mailer|null  $mailer  The mailer, or null for the site's.
 */
function mailerDispatcher(?Mailer $mailer = null): MailerDispatcher
{
    return new MailerDispatcher($mailer ?? app(Mailer::class), app(MergeTagRegistry::class), new NamedUnsubscribeLinks, '[unsubscribe]');
}

/**
 * The failure a dispatch throws.
 *
 * @param  Closure(): mixed  $dispatch  The dispatch.
 */
function mailerFailure(Closure $dispatch): DispatchFailed
{
    try {
        $dispatch();
    } catch (DispatchFailed $dispatchFailed) {
        return $dispatchFailed;
    }

    throw new RuntimeException('The dispatch did not fail.');
}

it('reads a pasted list of addresses, one per line or separated by commas or semicolons, with names in angle brackets', function (): void {
    $recipients = Recipient::parse("pat@example.org\n\"Lee Smith\" <Lee@Example.org>, sam@example.org; \r\n LEE@example.org\n\nRobin Jo Ray <robin@example.org>");

    expect(array_map(static fn (Recipient $recipient): array => [$recipient->email, $recipient->name, $recipient->firstName()], $recipients))->toBe([
        ['pat@example.org', '', ''],
        ['Lee@Example.org', 'Lee Smith', 'Lee'],
        ['sam@example.org', '', ''],
        ['robin@example.org', 'Robin Jo Ray', 'Robin'],
    ]);
});

it('names each pasted entry that is not an address, and accepts nothing from the paste', function (): void {
    expect(fn (): array => Recipient::parse("pat@example.org\nnot an address, Lee <lee@>"))
        ->toThrow(InvalidArgumentException::class, 'These are not email addresses: not an address; Lee <lee@>.');
});

it('refuses a recipient whose address is malformed or whose name runs over two lines', function (string $email, string $name): void {
    expect(fn (): Recipient => new Recipient($email, $name))->toThrow(InvalidArgumentException::class);
})->with([
    'malformed address' => ['pat', ''],
    'name on two lines' => ['pat@example.org', "Pat\nBcc: x@example.org"],
]);

it('holds a one-off send’s recipients in place of lists, and refuses a send with neither', function (): void {
    expect(oneOffRecord([new Recipient('pat@example.org')])->isOneOff())->toBeTrue()
        ->and(fn (): SendRecord => oneOffRecord([]))->toThrow(InvalidArgumentException::class, "The send record 'send-9' needs at least one list or recipient, and no empty list identifier.");
});

it('mails each recipient their own copy, filled for them, from the approved sender with its reply address', function (): void {
    Mail::fake();
    $result = mailerDispatcher()->dispatch(oneOffRecord([new Recipient('pat@example.org', 'Pat Doe'), new Recipient('lee@example.org')]));

    expect([$result->service, $result->reference, $result->state, $result->recipients])->toBe(['Mailer', 'mailer:send-9', DispatchState::Sent, 2]);
    Mail::assertSentCount(2);
    Mail::assertSent(CampaignMail::class, function (CampaignMail $mail): bool {
        $envelope = $mail->envelope();
        $from = $envelope->from;
        $replyTo = $envelope->replyTo[0] ?? null;

        return $mail->hasTo('pat@example.org', 'Pat Doe')
            && $from instanceof Address && $from->address === 'clinic@example.org' && $from->name === 'UAMS Clinic'
            && $replyTo instanceof Address && $replyTo->address === 'pat.author@example.org'
            && $envelope->subject === 'Hello Pat'
            && $mail->campaign->html->html === '<p>Hi Pat, from UAMS Health.</p><a href="https://example.test/unsubscribe?send=send-9&amp;to=pat%40example.org">Unsubscribe</a>'
            && $mail->campaign->text === "Hi Pat, from UAMS Health.\nUnsubscribe: https://example.test/unsubscribe?send=send-9&to=pat%40example.org"
            && $mail->headers()->text === ['List-Unsubscribe' => '<https://example.test/unsubscribe?send=send-9&to=pat%40example.org>', 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click'];
    });
    Mail::assertSent(CampaignMail::class, fn (CampaignMail $mail): bool => $mail->hasTo('lee@example.org') && $mail->envelope()->subject === 'Hello there'
        && str_contains($mail->campaign->text, 'to=lee%40example.org'));
});

it('refuses a send to lists, and Sendy refuses a one-off, each sending nothing', function (): void {
    Mail::fake();
    $listFailure = mailerFailure(fn (): mixed => mailerDispatcher()->dispatch(oneOffRecord([], ['LIST-A'])));
    $sendyFailure = mailerFailure(fn (): mixed => new SendyDispatcher(app(Factory::class), 'https://sendy.example.test', 'key', app(MergeTagRegistry::class))->dispatch(oneOffRecord([new Recipient('pat@example.org')])));

    expect([$listFailure->service, $listFailure->uncertain])->toBe(['Mailer', false])
        ->and($sendyFailure->service)->toBe('Sendy')
        ->and($sendyFailure->uncertain)->toBeFalse();
    Mail::assertNothingSent();
});

it('refuses a message that uses a merge tag no longer registered, sending to nobody', function (): void {
    Mail::fake();
    $record = oneOffRecord([new Recipient('pat@example.org')]);
    $broken = new SendRecord($record->id, $record->title, new CompiledCampaign('Hi %%merge:gone%%', '', new CompiledEmail('<p>Hi</p>'), 'Hi'), [], $record->sender, recipients: $record->recipients);

    expect(mailerFailure(fn (): mixed => mailerDispatcher()->dispatch($broken))->uncertain)->toBeFalse();
    Mail::assertNothingSent();
});

it('reads a mailer failure before the first message as refused, and after it as uncertain, saying how many went', function (int $failOn, bool $uncertain, string $answer): void {
    $mailer = new FailingMailer($failOn);
    $failure = mailerFailure(fn (): mixed => mailerDispatcher($mailer)->dispatch(oneOffRecord([new Recipient('pat@example.org'), new Recipient('lee@example.org'), new Recipient('sam@example.org')])));

    expect([$failure->uncertain, $failure->answer])->toBe([$uncertain, $answer])
        ->and($mailer->sent)->toBe($failOn - 1);
})->with([
    'first message' => [1, false, 'the mailer failed after 0 of 3 messages: Connection to mail.example.test refused.'],
    'second message' => [2, true, 'the mailer failed after 1 of 3 messages: Connection to mail.example.test refused.'],
]);
