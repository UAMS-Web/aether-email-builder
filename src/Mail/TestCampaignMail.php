<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use UAMSWeb\Aether\EmailBuilder\Compiler\CompiledCampaign;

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
    public const string SAMPLE_UNSUBSCRIBE = 'https://unsubscribe.example.invalid/test';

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
        $html = $this->fill($this->campaign->html->html);

        // Put the banner after the hidden preheader, so an inbox still previews the preheader.
        // With no preheader, put it at the start of the email's article, or of its body
        $preheader = strpos($html, 'class="aeb-preheader"');
        $close = $preheader === false ? false : strpos($html, '</div>', $preheader);
        if ($close !== false) {
            $at = $close + strlen('</div>');
        } elseif (preg_match('/<div role="article"[^>]*>/i', $html, $match, PREG_OFFSET_CAPTURE) === 1 || preg_match('/<body\b[^>]*>/i', $html, $match, PREG_OFFSET_CAPTURE) === 1) {
            $at = $match[0][1] + strlen($match[0][0]);
        } else {
            return self::BANNER.$html;
        }

        return substr($html, 0, $at)."\n".self::BANNER.substr($html, $at);
    }

    /**
     * The plain-text part: the compiled text with the sample unsubscribe address.
     */
    public function textPart(): string
    {
        return $this->fill($this->campaign->text);
    }

    /**
     * Fill the unsubscribe placeholder with the sample address, as written in either part.
     *
     * The HTML part holds the placeholder escaped, so a placeholder with `&` or a quote
     * in it is matched in that escaped form too.
     *
     * @param  string  $part  A compiled part.
     */
    private function fill(string $part): string
    {
        // The compiler writes it into the footer through e(), so match that form as well
        $forms = array_unique([$this->unsubscribePlaceholder, e($this->unsubscribePlaceholder)]);

        return str_replace($forms, self::SAMPLE_UNSUBSCRIBE, $part);
    }
}
