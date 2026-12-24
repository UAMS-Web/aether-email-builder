<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use UAMSWeb\Aether\EmailBuilder\Compiler\CompiledCampaign;
use UAMSWeb\Aether\EmailBuilder\Compiler\StampedCampaign;

/**
 * A campaign sent as a test to a few addresses: its compiled HTML and plain-text parts, marked as a test.
 *
 * The subject carries a prefix and the HTML part a banner above the campaign, so a
 * test is never mistaken for a real send. The unsubscribe placeholder, which the
 * sending service fills in for a real send, is filled with a sample address.
 */
final class TestCampaignMail extends Mailable
{
    /**
     * The text before the campaign's subject.
     */
    public const string SUBJECT_PREFIX = '[Test] ';

    /**
     * The address the unsubscribe placeholder is filled with, in a reserved domain that reaches no one.
     */
    public const string SAMPLE_UNSUBSCRIBE = StampedCampaign::SAMPLE_UNSUBSCRIBE;

    /**
     * The banner above the campaign, outside its container.
     */
    public const string BANNER = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#fff4ce" style="background-color: #fff4ce; border-collapse: collapse;"><tr><td align="center" style="padding: 12px 16px; color: #3d2e00; font-family: Arial, Helvetica, sans-serif; font-size: 14px; line-height: 20px;"><strong>Test send.</strong> This is a test of a campaign, sent to check it before it goes to a list.</td></tr></table>';

    /**
     * Hold the compiled campaign the test sends.
     *
     * @param  CompiledCampaign  $campaign  The compiled campaign.
     * @param  string  $unsubscribePlaceholder  The placeholder the sending service would replace with each recipient's link.
     */
    public function __construct(
        public readonly CompiledCampaign $campaign,
        public readonly string $unsubscribePlaceholder,
    ) {}

    /**
     * The subject, marked as a test.
     */
    public function envelope(): Envelope
    {
        return new Envelope(subject: self::SUBJECT_PREFIX.$this->campaign->subject);
    }

    /**
     * The HTML part with the banner, and the campaign's own plain-text part.
     */
    public function content(): Content
    {
        /** @var view-string $text The add-on's own view, which a host may override but not remove. */
        $text = 'aether-email-builder::mail.test-text';

        return new Content(
            text: $text,
            with: ['text' => $this->textPart()],
            htmlString: $this->htmlPart(),
        );
    }

    /**
     * The HTML part: the compiled HTML with the banner after the hidden preheader, and the sample unsubscribe address.
     */
    public function htmlPart(): string
    {
        return $this->stamped()->html();
    }

    /**
     * The plain-text part: the compiled text with the sample unsubscribe address.
     */
    public function textPart(): string
    {
        return $this->stamped()->text();
    }

    /**
     * The campaign stamped with the test banner.
     */
    private function stamped(): StampedCampaign
    {
        return new StampedCampaign($this->campaign, $this->unsubscribePlaceholder, self::BANNER);
    }
}
