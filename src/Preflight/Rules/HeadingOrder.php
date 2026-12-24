<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Preflight\Rules;

use UAMSWeb\Aether\EmailBuilder\Preflight\Finding;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightCampaign;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRule;

/**
 * Warn when a heading skips a level going down, such as a level 3 heading after a level 1.
 */
final readonly class HeadingOrder implements PreflightRule
{
    /**
     * The rule's identifier.
     */
    public const string ID = 'generic.heading_order';

    /**
     * {@inheritDoc}
     */
    public function check(PreflightCampaign $campaign): array
    {
        $findings = [];
        $previous = null;
        foreach ($campaign->source->blocks as $index => $block) {
            $level = ($block['type'] ?? null) === 'email_heading' && is_string($block['level'] ?? null) && preg_match('/^h([1-6])$/', $block['level'], $match) === 1
                ? (int) $match[1]
                : null;
            if ($level === null) {
                continue;
            }

            if ($previous !== null && $level > $previous + 1) {
                $findings[] = Finding::warning(
                    self::ID,
                    "Block {$index}, a level {$level} heading, follows a level {$previous} heading. Use level ".($previous + 1).' so a screen reader user does not miss a level.',
                    'WCAG 2.1 success criterion 1.3.1 (Info and Relationships), level A',
                );
            }

            $previous = $level;
        }

        return $findings;
    }
}
