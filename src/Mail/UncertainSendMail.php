<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Str;

/**
 * Tells the person who sent or scheduled a campaign that it may have gone out, and to check before sending it again. Plain text only.
 *
 * It does not repeat what the service answered, so nothing about a recipient can be in it.
 */
final class UncertainSendMail extends Mailable
{
    /**
     * The email.
     *
     * @param  string  $campaignTitle  The campaign's title.
     * @param  string  $service  The sending service's name.
     * @param  bool  $scheduled  Whether the send had a time set, rather than going at once.
     */
    public function __construct(
        public readonly string $campaignTitle,
        public readonly string $service,
        public readonly bool $scheduled = true,
    ) {}

    /**
     * The envelope: the subject. The sender is the host's configured mail sender.
     */
    public function envelope(): Envelope
    {
        return new Envelope(subject: __('May have gone out: :title', ['title' => Str::squish($this->campaignTitle)]));
    }

    /**
     * The content: a plain-text part.
     */
    public function content(): Content
    {
        /** @var view-string $text The add-on's own view, which a host may override but not remove. */
        $text = 'aether-email-builder::mail.text';

        return new Content(text: $text, with: ['text' => $this->textPart()]);
    }

    /**
     * What the email says.
     */
    public function textPart(): string
    {
        return implode("\n\n", [
            $this->scheduled
                ? __('The campaign ":title" was due to go out, but this site could not confirm that it did. It may have gone to everyone, to some people or to nobody.', ['title' => Str::squish($this->campaignTitle)])
                : __('You sent the campaign ":title", but this site could not confirm that it went out. It may have gone to everyone, to some people or to nobody.', ['title' => Str::squish($this->campaignTitle)]),
            __('Before you do anything else, look in the sending service (:service) to see whether it went out. Do not send it again until you know, or people could get it twice.', ['service' => $this->service]),
            __("It will not be tried again. The site's log says what went wrong."),
        ]);
    }
}
