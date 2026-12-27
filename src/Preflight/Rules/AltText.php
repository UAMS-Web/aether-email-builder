<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Preflight\Rules;

use UAMSWeb\Aether\EmailBuilder\Compiler\BlockNumber;
use UAMSWeb\Aether\EmailBuilder\Preflight\Finding;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightCampaign;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRule;

/**
 * Block a campaign with an image that has no alternative text and is not marked decorative, naming each one.
 *
 * It reads the blocks rather than the compiled HTML, so it names the image even
 * when the compiler refuses the campaign for it.
 */
final readonly class AltText implements PreflightRule
{
    /**
     * The rule's identifier.
     */
    public const string ID = 'generic.alt_text';

    /**
     * {@inheritDoc}
     */
    public function check(PreflightCampaign $campaign): array
    {
        $findings = [];
        foreach ($campaign->source->blocks as $index => $block) {
            $type = $block['type'] ?? null;
            $alt = $block['alt'] ?? null;
            $text = $block['text'] ?? null;
            if ($type === 'email_image' && ($block['decorative'] ?? false) !== true && (! is_string($alt) || trim($alt) === '')) {
                $findings[] = BlockNumber::label($index).', an image, has no alternative text. Describe what the image shows, or mark it decorative if it adds nothing a reader needs.';
            } elseif ($type === 'text' && is_string($text) && preg_match('#<\s*img\b#i', $text) === 1) {
                $findings[] = BlockNumber::label($index)."'s rich text holds an image. Remove it and add the image as an image block with alternative text.";
            }
        }

        return array_map(fn (string $message): Finding => Finding::blocker(
            self::ID,
            $message,
            'WCAG 2.1 success criterion 1.1.1 (Non-text Content), level A, the same criterion Section 508 adopts from WCAG 2.0',
        ), $findings);
    }
}
