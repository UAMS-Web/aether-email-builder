<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Preflight\Rules;

use UAMSWeb\Aether\EmailBuilder\Compiler\PlainText;
use UAMSWeb\Aether\EmailBuilder\Preflight\Finding;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightCampaign;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRule;

/**
 * Warn when a campaign is mostly images, with too few words of text for each one.
 *
 * A reader whose client blocks images sees little, and spam filters weigh such messages against the sender.
 */
final readonly class ImageTextRatio implements PreflightRule
{
    /**
     * The rule's identifier.
     */
    public const string ID = 'generic.image_text_ratio';

    /**
     * Hold the fewest words of text each image should have beside it.
     *
     * @param  int  $wordsPerImage  The fewest words per image that do not warn.
     */
    public function __construct(private int $wordsPerImage) {}

    /**
     * {@inheritDoc}
     */
    public function check(PreflightCampaign $campaign): array
    {
        // Count the images, and the words of every block but the images
        $blocks = $campaign->source->blocks;
        $images = count(array_filter($blocks, fn (array $block): bool => ($block['type'] ?? null) === 'email_image'));
        if ($images === 0) {
            return [];
        }

        // Leave out the addresses the text part spells out, which a reader never sees as words
        $text = PlainText::body(array_values(array_filter($blocks, fn (array $block): bool => ($block['type'] ?? null) !== 'email_image')));
        $text = (string) preg_replace('#\b[a-z][a-z0-9+.-]*:\S+#i', ' ', $text);

        // Count a run of letters or digits as a word, and each character of a script written without spaces as one
        $words = (int) preg_match_all('/[\p{Han}\p{Hiragana}\p{Katakana}]|[^\s\p{P}\p{S}\p{Han}\p{Hiragana}\p{Katakana}]+/u', $text);
        $needed = $images * $this->wordsPerImage;

        return $words < $needed ? [Finding::warning(
            self::ID,
            "The campaign has {$images} ".($images === 1 ? 'image' : 'images')." and {$words} words of text, under the {$needed} words its images call for. Add text, or use fewer images.",
            'Email guardrail catalog, image-to-text ratio (UAMS-Web/aether-email-builder#16)',
        )] : [];
    }
}
