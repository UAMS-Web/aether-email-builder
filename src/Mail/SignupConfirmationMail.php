<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use UAMSWeb\Aether\EmailBuilder\Signup\SignupConfirmation;

/**
 * The double opt-in confirmation email of a signup, compiled by {@see SignupConfirmation}.
 */
final class SignupConfirmationMail extends Mailable
{
    /**
     * The email.
     *
     * @param  string  $subjectLine  The subject.
     * @param  string  $htmlPart  The compiled HTML part.
     * @param  string  $textPart  The compiled plain-text part.
     */
    public function __construct(
        public readonly string $subjectLine,
        public readonly string $htmlPart,
        public readonly string $textPart,
    ) {}

    /**
     * The envelope: the subject. The sender is the host's configured mail sender.
     */
    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine);
    }

    /**
     * The content: the compiled HTML and plain-text parts.
     */
    public function content(): Content
    {
        /** @var view-string $text The add-on's own view, which a host may override but not remove. */
        $text = 'aether-email-builder::mail.text';

        return new Content(
            text: $text,
            with: ['text' => $this->textPart],
            htmlString: $this->htmlPart,
        );
    }
}
