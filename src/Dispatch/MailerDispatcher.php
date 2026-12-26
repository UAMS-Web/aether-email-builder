<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Dispatch;

use Illuminate\Contracts\Mail\Mailer;
use InvalidArgumentException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use UAMSWeb\Aether\EmailBuilder\Compiler\CompiledCampaign;
use UAMSWeb\Aether\EmailBuilder\Compiler\CompiledEmail;
use UAMSWeb\Aether\EmailBuilder\Mail\CampaignMail;
use UAMSWeb\Aether\EmailBuilder\MergeTags\MergeTagRegistry;

/**
 * Sends a one-off send through the site's own mailer: one message to each of its recipients.
 *
 * Each message is the frozen campaign filled with that recipient's values and their own
 * unsubscribe link, from the approved sender. The mailer tracks nothing, so a send is
 * aggregate-only whatever its tracking says. It sends at once; a scheduled send is held back
 * by the queue until its time, not here.
 */
final readonly class MailerDispatcher implements CampaignDispatcher
{
    /**
     * The dispatcher.
     *
     * @param  Mailer  $mailer  The site's mailer.
     * @param  MergeTagRegistry  $tags  Fills the merge tags for each recipient.
     * @param  UnsubscribeLinks  $unsubscribe  Gives each recipient their unsubscribe link.
     * @param  string  $unsubscribePlaceholder  The placeholder the compiler writes where the unsubscribe link goes.
     */
    public function __construct(
        private Mailer $mailer,
        private MergeTagRegistry $tags,
        private UnsubscribeLinks $unsubscribe,
        private string $unsubscribePlaceholder,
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

        // Build every message before sending any, so a campaign that cannot be filled sends nothing
        $messages = [];
        foreach ($record->recipients as $recipient) {
            $values = [...$record->sharedValues, 'first_name' => $recipient->firstName()];
            try {
                $filled = $this->tags->fill($record->message, $values);
            } catch (InvalidArgumentException $invalidArgumentException) {
                throw DispatchFailed::refused($this->service(), $record->id, $invalidArgumentException->getMessage());
            }

            $link = $this->unsubscribe->link($recipient, $record);
            $messages[] = [$recipient, new CampaignMail($this->withLink($filled, $link), $record->sender, $link)];
        }

        // Send one message to each recipient. A failure before the first has gone is a refusal;
        // after it, some people have the email, so it is uncertain and says how many
        $sent = 0;
        foreach ($messages as [$recipient, $mail]) {
            try {
                $this->mailer->send($mail->to($recipient->email, $recipient->name === '' ? null : $recipient->name));
            } catch (TransportExceptionInterface $transportException) {
                $answer = "the mailer failed after {$sent} of ".count($messages).' messages: '.$transportException->getMessage();

                throw $sent === 0
                    ? DispatchFailed::refused($this->service(), $record->id, $answer)
                    : DispatchFailed::uncertain($this->service(), $record->id, $answer, $transportException);
            }

            $sent++;
        }

        return new DispatchResult($this->service(), "mailer:{$record->id}", DispatchState::Sent, $sent);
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
