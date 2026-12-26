<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use UAMSWeb\Aether\EmailBuilder\Compiler\CompiledCampaign;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Sender;

/**
 * One recipient's copy of a one-off send: the frozen message, filled for them, from the approved sender.
 */
final class CampaignMail extends Mailable
{
    /**
     * The message.
     *
     * @param  CompiledCampaign  $campaign  The compiled campaign, filled for this recipient.
     * @param  Sender  $sender  The approved sender, whose address is the From and whose reply address is the Reply-To.
     * @param  string  $unsubscribeUrl  This recipient's unsubscribe link.
     */
    public function __construct(
        public readonly CompiledCampaign $campaign,
        public readonly Sender $sender,
        public readonly string $unsubscribeUrl,
    ) {}

    /**
     * The From, Reply-To and subject.
     */
    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address($this->sender->email, $this->sender->name),
            replyTo: [new Address($this->sender->replyTo)],
            subject: $this->campaign->subject,
        );
    }

    /**
     * The HTML and plain-text parts.
     */
    public function content(): Content
    {
        /** @var view-string $text The add-on's own view, which a host may override but not remove. */
        $text = 'aether-email-builder::mail.text';

        return new Content(
            text: $text,
            with: ['text' => $this->campaign->text],
            htmlString: $this->campaign->html->html,
        );
    }

    /**
     * The one-click unsubscribe headers (RFC 8058), which mailbox providers show as an unsubscribe button.
     */
    public function headers(): Headers
    {
        return new Headers(text: [
            'List-Unsubscribe' => "<{$this->unsubscribeUrl}>",
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ]);
    }
}
