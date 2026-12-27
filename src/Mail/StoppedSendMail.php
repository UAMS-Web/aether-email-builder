<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Str;

/**
 * Tells the person who sent or scheduled a campaign that it was stopped, and why. Plain text only.
 */
final class StoppedSendMail extends Mailable
{
    /**
     * The email.
     *
     * @param  string  $campaignTitle  The campaign's title.
     * @param  list<string>  $reasons  Why it was stopped, one sentence or more each.
     * @param  bool  $scheduled  Whether the send had a time set, rather than going at once.
     */
    public function __construct(
        public readonly string $campaignTitle,
        public readonly array $reasons,
        public readonly bool $scheduled = true,
    ) {}

    /**
     * The envelope: the subject. The sender is the host's configured mail sender.
     */
    public function envelope(): Envelope
    {
        return new Envelope(subject: __('Not sent: :title', ['title' => Str::squish($this->campaignTitle)]));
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
                ? __('The campaign ":title" was due to go out, and it was stopped. It was sent to nobody.', ['title' => Str::squish($this->campaignTitle)])
                : __('You sent the campaign ":title", and it was stopped before it went out. It was sent to nobody.', ['title' => Str::squish($this->campaignTitle)]),
            __('Why:'),
            implode("\n", array_map(static fn (string $reason): string => '- '.Str::squish($reason), $this->reasons)),
            __('It will not be tried again. Correct the campaign, have it approved again, then send it again.'),
        ]);
    }
}
