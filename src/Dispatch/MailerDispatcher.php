<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Dispatch;

use Illuminate\Contracts\Mail\Mailer;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use UAMSWeb\Aether\EmailBuilder\Compiler\CompiledCampaign;
use UAMSWeb\Aether\EmailBuilder\Compiler\CompiledEmail;
use UAMSWeb\Aether\EmailBuilder\Mail\CampaignMail;
use UAMSWeb\Aether\EmailBuilder\MergeTags\MergeTagRegistry;

/**
 * Sends a one-off send through the site's own mailer: one message to each of its recipients.
 *
 * Each message is the frozen campaign filled with that recipient's values and their own
 * unsubscribe link, from the approved sender, once everyone who opted out, bounced or complained
 * is dropped. The mailer tracks nothing, so a send is
 * aggregate-only whatever its tracking says. It sends at once; a scheduled send is held back
 * by the queue until its time, not here.
 */
final readonly class MailerDispatcher implements BatchedDispatcher
{
    /**
     * How many recipients one batch holds.
     *
     * At about a third of a second a message, a batch takes well under the 60 seconds a queue
     * worker gives a job by default.
     */
    public const int BATCH_SIZE = 50;

    /**
     * The dispatcher.
     *
     * @param  Mailer  $mailer  The site's mailer.
     * @param  MergeTagRegistry  $tags  Fills the merge tags for each recipient.
     * @param  UnsubscribeLinks  $unsubscribe  Gives each recipient their unsubscribe link.
     * @param  string  $unsubscribePlaceholder  The placeholder the compiler writes where the unsubscribe link goes.
     * @param  Suppression  $suppression  Drops each recipient who opted out of, bounced from or complained about the site's email.
     */
    public function __construct(
        private Mailer $mailer,
        private MergeTagRegistry $tags,
        private UnsubscribeLinks $unsubscribe,
        private string $unsubscribePlaceholder,
        private Suppression $suppression,
    ) {}

    /**
     * {@inheritDoc}
     */
    public function service(): string
    {
        return 'Mailer';
    }

    /**
     * {@inheritDoc}
     */
    public function dispatch(SendRecord $record): DispatchResult
    {
        if (! $record->isOneOff()) {
            throw DispatchFailed::refused($this->service(), $record->id, 'the mailer sends a one-off send to its own recipients, and this send is to lists; the Sendy dispatcher sends those.');
        }

        // Drop everyone who opted out, bounced or complained before anything is built; a check
        // that cannot be made sends nothing rather than risk sending to them
        try {
            $kept = $this->suppression->keep($record->recipients, $record->site);
        } catch (RuntimeException $runtimeException) {
            throw DispatchFailed::refused($this->service(), $record->id, 'the recipients could not be checked against opt-outs, so nobody was sent to: '.$runtimeException->getMessage());
        }

        $suppressed = count($record->recipients) - count($kept);
        if ($kept === []) {
            throw DispatchFailed::refused($this->service(), $record->id, "every one of the {$suppressed} recipients has opted out, bounced or complained, so nobody was sent to.");
        }

        $record = $record->withRecipients($kept);

        // Build every message before sending any, so a campaign that cannot be filled sends nothing
        $messages = $this->messages($record, $record->recipients);

        // Send one message to each recipient. A recipient the mail server refuses by name, such as
        // a mailbox that does not exist, is skipped and counted. Any other failure stops the send:
        // a message may have been taken before its answer was lost, so it is uncertain, and it says
        // how many went. A failure's text is kept without the addresses it may quote
        $sent = 0;
        $rejected = 0;
        foreach ($messages as [$recipient, $mail]) {
            try {
                $this->mailer->send($mail->to($recipient->email, $recipient->name === '' ? null : $recipient->name));
            } catch (UnexpectedResponseException $unexpectedResponseException) {
                if ($unexpectedResponseException->getCode() === 421) {
                    throw $this->stopped($record, $sent, count($messages), $unexpectedResponseException);
                }

                $rejected++;

                continue;
            } catch (TransportExceptionInterface $transportException) {
                throw $this->stopped($record, $sent, count($messages), $transportException);
            }

            $sent++;
        }

        if ($sent === 0) {
            throw DispatchFailed::refused($this->service(), $record->id, "the mail server refused every one of the {$rejected} recipients.");
        }

        return new DispatchResult($this->service(), "mailer:{$record->id}", DispatchState::Sent, $sent, $rejected, $suppressed);
    }

    /**
     * {@inheritDoc}
     */
    public function batchSize(): int
    {
        return self::BATCH_SIZE;
    }

    /**
     * {@inheritDoc}
     */
    public function check(SendRecord $record): void
    {
        if (! $record->isOneOff()) {
            throw DispatchFailed::refused($this->service(), $record->id, 'the mailer sends a one-off send to its own recipients, and this send is to lists; the Sendy dispatcher sends those.');
        }

        // Fill every message once, so a campaign that cannot be filled sends no batch at all
        $this->messages($record, $record->recipients);
    }

    /**
     * {@inheritDoc}
     */
    public function dispatchBatch(SendRecord $record, int $batch): BatchResult
    {
        $recipients = array_slice($record->recipients, $batch * self::BATCH_SIZE, self::BATCH_SIZE);

        // Drop everyone who opted out, bounced or complained; a check that cannot be made sends
        // nobody in the batch rather than risk sending to them
        try {
            $kept = $this->suppression->keep($recipients, $record->site);
        } catch (RuntimeException $runtimeException) {
            throw DispatchFailed::refused($this->service(), $record->id, 'the recipients could not be checked against opt-outs, so nobody in this batch was sent to: '.$runtimeException->getMessage());
        }

        $suppressed = count($recipients) - count($kept);
        if ($kept === []) {
            return new BatchResult(0, 0, $suppressed);
        }

        // Send one message to each recipient, as a whole send does: a mailbox the server refuses by
        // name is counted, and any other failure stops the batch with the in-flight message unknown
        $messages = $this->messages($record, $kept);
        $sent = 0;
        $rejected = 0;
        foreach ($messages as [$recipient, $mail]) {
            try {
                $this->mailer->send($mail->to($recipient->email, $recipient->name === '' ? null : $recipient->name));
            } catch (UnexpectedResponseException $unexpectedResponseException) {
                if ($unexpectedResponseException->getCode() === 421) {
                    return new BatchResult($sent, $rejected, $suppressed, $this->unfinished($messages, $sent + $rejected), self::describe($unexpectedResponseException));
                }

                $rejected++;

                continue;
            } catch (TransportExceptionInterface $transportException) {
                return new BatchResult($sent, $rejected, $suppressed, $this->unfinished($messages, $sent + $rejected), self::describe($transportException));
            }

            $sent++;
        }

        return new BatchResult($sent, $rejected, $suppressed);
    }

    /**
     * Fill a message for each of some recipients.
     *
     * @param  SendRecord  $record  The send.
     * @param  list<Recipient>  $recipients  The recipients to fill a message for.
     * @return list<array{0: Recipient, 1: CampaignMail}> Each recipient and their message.
     *
     * @throws DispatchFailed When the campaign cannot be filled, so nothing is sent.
     */
    private function messages(SendRecord $record, array $recipients): array
    {
        $messages = [];
        foreach ($recipients as $recipient) {
            $values = [...$record->sharedValues, 'first_name' => $recipient->firstName()];
            try {
                $filled = $this->tags->fill($record->message, $values);
            } catch (InvalidArgumentException $invalidArgumentException) {
                throw DispatchFailed::refused($this->service(), $record->id, $invalidArgumentException->getMessage());
            }

            $link = $this->unsubscribe->link($recipient, $record);
            $messages[] = [$recipient, new CampaignMail($this->withLink($filled, $link), $record->sender, $link)];
        }

        return $messages;
    }

    /**
     * The recipients of a batch from the one in flight onward.
     *
     * @param  list<array{0: Recipient, 1: CampaignMail}>  $messages  The batch's messages.
     * @param  int  $from  The position of the message the mailer stopped on.
     * @return list<Recipient> Their recipients.
     */
    private function unfinished(array $messages, int $from): array
    {
        return array_map(static fn (array $message): Recipient => $message[0], array_slice($messages, $from));
    }

    /**
     * What the mailer said when it stopped a batch, with each address replaced.
     *
     * @param  TransportExceptionInterface  $error  What the mailer said.
     */
    private static function describe(TransportExceptionInterface $error): string
    {
        $text = (string) preg_replace('/[^\s<>"\'(),;:]+@[^\s<>"\'(),;:]+/', '[address]', $error->getMessage());

        return $error::class.": {$text}";
    }

    /**
     * The failure of a send the mailer stopped partway, as uncertain, since the message in flight may have been taken.
     *
     * Its text names the mailer's exception and quotes its message with each address replaced.
     *
     * @param  SendRecord  $record  The send.
     * @param  int  $sent  How many messages the mailer took.
     * @param  int  $total  How many there were.
     * @param  TransportExceptionInterface  $error  What the mailer said.
     */
    private function stopped(SendRecord $record, int $sent, int $total, TransportExceptionInterface $error): DispatchFailed
    {
        // The mailer's own exception is not chained, as the log would print its raw text
        return DispatchFailed::uncertain($this->service(), $record->id, "the mailer stopped after {$sent} of {$total} messages, and the one in flight may have gone: ".self::describe($error));
    }

    /**
     * Put the recipient's unsubscribe link where the compiler wrote the placeholder, in both parts.
     *
     * The HTML part may hold the placeholder escaped, so both forms are matched, and the link is written escaped.
     *
     * @param  CompiledCampaign  $campaign  The filled campaign.
     * @param  string  $link  The recipient's unsubscribe link.
     */
    private function withLink(CompiledCampaign $campaign, string $link): CompiledCampaign
    {
        // The compiler writes it into the footer through e(), so match that form as well
        $forms = array_unique([$this->unsubscribePlaceholder, e($this->unsubscribePlaceholder)]);
        $html = str_replace($forms, e($link), $campaign->html->html);

        return new CompiledCampaign(
            $campaign->subject,
            $campaign->preheader,
            new CompiledEmail($html),
            str_replace($this->unsubscribePlaceholder, $link, $campaign->text),
        );
    }
}
