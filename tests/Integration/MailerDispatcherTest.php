<?php

declare(strict_types=1);

use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Http\Client\Factory;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\PendingMail;
use Illuminate\Mail\SentMessage;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\SentMessage as SymfonySentMessage;
use Symfony\Component\Mime\Address as SymfonyAddress;
use Symfony\Component\Mime\Email;
use UAMSWeb\Aether\EmailBuilder\Compiler\CompiledCampaign;
use UAMSWeb\Aether\EmailBuilder\Compiler\CompiledEmail;
use UAMSWeb\Aether\EmailBuilder\Dispatch\DispatchFailed;
use UAMSWeb\Aether\EmailBuilder\Dispatch\DispatchState;
use UAMSWeb\Aether\EmailBuilder\Dispatch\MailerDispatcher;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Recipient;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Sender;
use UAMSWeb\Aether\EmailBuilder\Dispatch\SendRecord;
use UAMSWeb\Aether\EmailBuilder\Dispatch\SendyDispatcher;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Suppression;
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
 * A suppression check that drops the given addresses, or cannot be made at all.
 */
final class ListedSuppression implements Suppression
{
    /**
     * The sites each check was asked about.
     *
     * @var list<string>
     */
    public array $sites = [];

    /**
     * The check.
     *
     * @param  list<string>  $dropped  The addresses to drop.
     * @param  bool  $fails  Whether it cannot be made.
     */
    public function __construct(private readonly array $dropped = [], private readonly bool $fails = false) {}

    /**
     * {@inheritDoc}
     */
    public function keep(array $recipients, string $site): array
    {
        $this->sites[] = $site;
        if ($this->fails) {
            throw new RuntimeException("Sendy could not say whether a recipient may be sent to on the list 'LIST-A'.");
        }

        return array_values(array_filter($recipients, fn (Recipient $recipient): bool => ! in_array($recipient->email, $this->dropped, true)));
    }
}

/**
 * A mailer that throws the given failure on a given message, counting from one, and otherwise sends nothing.
 */
final class FailingMailer implements Mailer
{
    /**
     * How many messages it was handed.
     */
    public int $attempts = 0;

    /**
     * How many messages it took.
     */
    public int $sent = 0;

    /**
     * The mailer.
     *
     * @param  array<int, TransportExceptionInterface>  $failures  The failure for each message that fails.
     */
    public function __construct(private readonly array $failures) {}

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
        $this->attempts++;
        if (isset($this->failures[$this->attempts])) {
            throw $this->failures[$this->attempts];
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
        site: 'default',
    );
}

/**
 * The mailer dispatcher, on the given mailer or the site's, with the given suppression check or one that drops nobody.
 *
 * @param  Mailer|null  $mailer  The mailer, or null for the site's.
 * @param  Suppression|null  $suppression  The suppression check.
 */
function mailerDispatcher(?Mailer $mailer = null, ?Suppression $suppression = null): MailerDispatcher
{
    return new MailerDispatcher($mailer ?? app(Mailer::class), app(MergeTagRegistry::class), new NamedUnsubscribeLinks, '[unsubscribe]', $suppression ?? new ListedSuppression);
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
    $recipients = Recipient::parse("pat@example.org\n\"Lee Smith\" <Lee@Example.org>, sam@example.org; \r\n LEE@example.org\n\nRobin Jo Ray <robin@example.org>; Doe, Dana <dana@example.org>, \"Ray, Kim\" <kim@example.org>\n\"unclosed <jo@example.org>\nzed@example.org; \"Lou Ash; MD\" <lou@example.org>");

    expect(array_map(static fn (Recipient $recipient): array => [$recipient->email, $recipient->name, $recipient->firstName()], $recipients))->toBe([
        ['pat@example.org', '', ''],
        ['Lee@Example.org', 'Lee Smith', 'Lee'],
        ['sam@example.org', '', ''],
        ['robin@example.org', 'Robin Jo Ray', 'Robin'],
        ['dana@example.org', 'Doe, Dana', 'Dana'],
        ['kim@example.org', 'Ray, Kim', 'Kim'],
        ['jo@example.org', 'unclosed', 'unclosed'],
        ['zed@example.org', '', ''],
        ['lou@example.org', 'Lou Ash; MD', 'Lou'],
    ]);
});

it('takes a first name past credentials and suffixes', function (string $name, string $first): void {
    expect(new Recipient('pat@example.org', $name)->firstName())->toBe($first);
})->with([
    'credentials after First Last' => ['Pat Doe, MD', 'Pat'],
    'credentials after Last, First' => ['Doe, Pat, MD', 'Pat'],
    'several, with periods' => ['Pat Doe, M.D., Ph.D.', 'Pat'],
    'several in one part' => ['Pat Doe, MSN APRN', 'Pat'],
    'a suffix' => ['Doe, Pat, Jr.', 'Pat'],
    'a suffix between' => ['Doe, Jr., Pat', 'Pat'],
    'a family name alone' => ['Doe, MD', ''],
    'a middle initial' => ['Doe, Pat Q.', 'Pat'],
    'a given name spelled like a degree' => ['Doe, Ma', 'Ma'],
    'a trailing comma' => ['Pat Doe,', 'Pat'],
]);

it('names each pasted entry that is not an address, and accepts nothing from the paste', function (): void {
    expect(fn (): array => Recipient::parse("pat@example.org\nnot an address; Lee <lee@>, sam@example.org"))
        ->toThrow(InvalidArgumentException::class, 'These are not email addresses: not an address; Lee <lee@>.');
});

it('refuses a recipient whose address is malformed or whose name runs over two lines', function (string $email, string $name): void {
    expect(fn (): Recipient => new Recipient($email, $name))->toThrow(InvalidArgumentException::class);
})->with([
    'malformed address' => ['pat', ''],
    'name on two lines' => ['pat@example.org', "Pat\nBcc: x@example.org"],
]);

it('holds a one-off send’s recipients in place of lists, and refuses a send with neither or both', function (): void {
    expect(oneOffRecord([new Recipient('pat@example.org')])->isOneOff())->toBeTrue()
        ->and(oneOffRecord([], ['LIST-A'])->isOneOff())->toBeFalse()
        ->and(fn (): SendRecord => oneOffRecord([]))->toThrow(InvalidArgumentException::class, "The send record 'send-9' needs lists or recipients, not both, and no empty list identifier.")
        ->and(fn (): SendRecord => oneOffRecord([new Recipient('pat@example.org')], ['LIST-A']))->toThrow(InvalidArgumentException::class, 'not both');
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

it('skips and counts a recipient the mail server refuses by name, without the address in what it keeps', function (): void {
    $logged = [];
    Log::listen(function (MessageLogged $line) use (&$logged): void {
        $logged[] = $line->message;
    });
    $mailer = new FailingMailer([2 => new UnexpectedResponseException('Expected response code "250/251/252" but got code "550", with message "550 5.1.1 <lee@example.org>: Recipient address rejected".', 550)]);
    $result = mailerDispatcher($mailer)->dispatch(oneOffRecord([new Recipient('pat@example.org'), new Recipient('lee@example.org'), new Recipient('sam@example.org')]));

    expect([$result->state, $result->recipients, $result->rejected, $mailer->attempts])->toBe([DispatchState::Sent, 2, 1, 3])
        ->and($result->reference)->toBe('mailer:send-9')
        ->and($logged)->toBe([]);
});

it('refuses a send whose every recipient the mail server refused', function (): void {
    $refusal = new UnexpectedResponseException('550 5.1.1 <pat@example.org>: Recipient address rejected', 550);
    $failure = mailerFailure(fn (): mixed => mailerDispatcher(new FailingMailer([1 => $refusal, 2 => $refusal]))->dispatch(oneOffRecord([new Recipient('pat@example.org'), new Recipient('lee@example.org')])));

    expect([$failure->uncertain, $failure->answer])->toBe([false, 'the mail server refused every one of the 2 recipients.']);
});

it('stops a send the mailer fails partway, as uncertain from the first message on, saying how many went and naming no address', function (int $failOn, TransportExceptionInterface $error, string $answer): void {
    $mailer = new FailingMailer([$failOn => $error]);
    $failure = mailerFailure(fn (): mixed => mailerDispatcher($mailer)->dispatch(oneOffRecord([new Recipient('pat@example.org'), new Recipient('lee@example.org'), new Recipient('sam@example.org')])));

    expect([$failure->uncertain, $failure->answer, $failure->getPrevious()])->toBe([true, $answer, null])
        ->and($mailer->attempts)->toBe($failOn);
})->with([
    'timed out on the first message' => [1, new TransportException('Connection to "mail.example.test:25" timed out.'), 'the mailer stopped after 0 of 3 messages, and the one in flight may have gone: Symfony\Component\Mailer\Exception\TransportException: Connection to "mail.example.test:25" timed out.'],
    'server closing on the second' => [2, new UnexpectedResponseException('421 4.7.0 <lee@example.org> try again later', 421), 'the mailer stopped after 1 of 3 messages, and the one in flight may have gone: Symfony\Component\Mailer\Exception\UnexpectedResponseException: 421 4.7.0 <[address]> try again later'],
]);

it('builds a real message with the parts, sender, reply address, recipient and one-click unsubscribe headers', function (): void {
    config(['mail.default' => 'array']);
    mailerDispatcher()->dispatch(oneOffRecord([new Recipient('pat@example.org', 'Doe, Pat')]));

    /** @var ArrayTransport $transport */
    $transport = app('mail.manager')->mailer('array')->getSymfonyTransport();
    $sent = $transport->messages()->sole();
    if (! $sent instanceof SymfonySentMessage) {
        throw new RuntimeException('The array mailer did not keep a sent message.');
    }

    $message = $sent->getOriginalMessage();
    $link = 'https://example.test/unsubscribe?send=send-9&to=pat%40example.org';

    if (! $message instanceof Email) {
        throw new RuntimeException('The sent message is not an email.');
    }

    expect($message->getHeaders()->getHeaderBody('List-Unsubscribe'))->toBe("<{$link}>")
        ->and($message->getHeaders()->getHeaderBody('List-Unsubscribe-Post'))->toBe('List-Unsubscribe=One-Click')
        ->and(array_map(static fn (SymfonyAddress $address): string => $address->toString(), [...$message->getFrom(), ...$message->getReplyTo(), ...$message->getTo()]))
        ->toBe(['"UAMS Clinic" <clinic@example.org>', 'pat.author@example.org', '"Doe, Pat" <pat@example.org>'])
        ->and($message->getSubject())->toBe('Hello Pat')
        ->and($message->getHtmlBody())->toContain('&amp;to=pat%40example.org')
        ->and(trim((string) $message->getTextBody()))->toBe("Hi Pat, from UAMS Health.\nUnsubscribe: {$link}");
});

it('drops and counts each recipient opted out, bounced or complained on a list of the site, before sending', function (): void {
    Mail::fake();
    $suppression = new ListedSuppression(['lee@example.org']);
    $result = mailerDispatcher(suppression: $suppression)->dispatch(oneOffRecord([new Recipient('pat@example.org'), new Recipient('lee@example.org'), new Recipient('sam@example.org')]));

    expect([$result->recipients, $result->suppressed, $suppression->sites])->toBe([2, 1, ['default']]);
    Mail::assertSentCount(2);
    Mail::assertNotSent(CampaignMail::class, fn (CampaignMail $mail): bool => $mail->hasTo('lee@example.org'));
});

it('refuses a send whose every recipient opted out, or whose opt-outs cannot be checked, sending to nobody', function (ListedSuppression $suppression, string $answer): void {
    Mail::fake();
    $failure = mailerFailure(fn (): mixed => mailerDispatcher(suppression: $suppression)->dispatch(oneOffRecord([new Recipient('pat@example.org'), new Recipient('lee@example.org')])));

    expect([$failure->uncertain, $failure->answer])->toBe([false, $answer]);
    Mail::assertNothingSent();
})->with([
    'all opted out' => [fn (): ListedSuppression => new ListedSuppression(['pat@example.org', 'lee@example.org']), 'every one of the 2 recipients has opted out, bounced or complained, so nobody was sent to.'],
    'check failed' => [fn (): ListedSuppression => new ListedSuppression(fails: true), "the recipients could not be checked against opt-outs, so nobody was sent to: Sendy could not say whether a recipient may be sent to on the list 'LIST-A'."],
]);
