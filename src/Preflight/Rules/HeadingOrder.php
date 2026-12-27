<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Preflight\Rules;

use UAMSWeb\Aether\EmailBuilder\Compiler\BlockNumber;
use UAMSWeb\Aether\EmailBuilder\Compiler\EmailCompiler;
use UAMSWeb\Aether\EmailBuilder\Content\ContentSources;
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
            // Read each heading's level as the compiler renders it
            foreach (self::levels($block) as $level) {
                if ($previous !== null && $level > $previous + 1) {
                    $findings[] = Finding::warning(
                        self::ID,
                        BlockNumber::label($index).", a level {$level} heading, follows a level {$previous} heading. Use level ".($previous + 1).' so a screen reader user does not miss a level.',
                        'WCAG 2.1 success criterion 1.3.1 (Info and Relationships), level A',
                    );
                }

                $previous = $level;
            }
        }

        return $findings;
    }

    /**
     * The levels of the headings a block renders: its own for a heading, and for a content
     * block its heading's and each item's.
     *
     * @param  array<string, mixed>  $block  The block.
     * @return list<int>
     */
    private static function levels(array $block): array
    {
        if (($block['type'] ?? null) === 'email_heading') {
            return [EmailCompiler::headingLevel($block['level'] ?? null)];
        }

        if (! in_array($block['type'] ?? null, ContentSources::SETS, true) || ContentSources::items($block) === []) {
            return [];
        }

        $headed = is_string($block['heading'] ?? null) && trim($block['heading']) !== '';

        return $headed ? [2, 3] : [2];
    }
}
