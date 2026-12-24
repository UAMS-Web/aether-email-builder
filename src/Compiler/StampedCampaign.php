<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Compiler;

/**
 * A compiled campaign marked so it cannot go out as it is: a banner in its HTML part, and a sample unsubscribe address in both parts.
 *
 * A test send and a preview download both stamp the campaign this way. The
 * unsubscribe placeholder, which the sending service fills for a real send, is
 * filled with an address in a reserved domain, so a stamped copy pasted into the
 * service sends no working unsubscribe link and is plainly not the campaign itself.
 */
final readonly class StampedCampaign
{
    /**
     * The address the unsubscribe placeholder is filled with, in a reserved domain that reaches no one.
     */
    public const string SAMPLE_UNSUBSCRIBE = 'https://unsubscribe.example.invalid/test';

    /**
     * Hold the campaign and what marks it.
     *
     * @param  CompiledCampaign  $campaign  The compiled campaign.
     * @param  string  $unsubscribePlaceholder  The placeholder the sending service would replace with each recipient's link.
     * @param  string  $banner  The HTML banner put at the top of the email.
     * @param  string  $textNotice  A line put before the plain-text part, or nothing.
     */
    public function __construct(
        public CompiledCampaign $campaign,
        public string $unsubscribePlaceholder,
        public string $banner,
        public string $textNotice = '',
    ) {}

    /**
     * The HTML part: the compiled HTML with the banner after the hidden preheader, and the sample unsubscribe address.
     */
    public function html(): string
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
            return $this->banner.$html;
        }

        return substr($html, 0, $at)."\n".$this->banner.substr($html, $at);
    }

    /**
     * The plain-text part: the notice, if any, then the compiled text with the sample unsubscribe address.
     */
    public function text(): string
    {
        $text = $this->fill($this->campaign->text);

        return $this->textNotice === '' ? $text : $this->textNotice."\n\n".$text;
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
