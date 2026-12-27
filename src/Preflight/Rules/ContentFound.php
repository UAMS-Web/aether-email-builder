<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Preflight\Rules;

use UAMSWeb\Aether\EmailBuilder\Compiler\BlockNumber;
use UAMSWeb\Aether\EmailBuilder\Content\ContentSources;
use UAMSWeb\Aether\EmailBuilder\Preflight\Finding;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightCampaign;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRule;

/**
 * Warns of a content block that lists nothing, or leaves out something picked.
 */
final class ContentFound implements PreflightRule
{
    /**
     * The rule's identifier.
     */
    public const string ID = 'generic.content';

    public function check(PreflightCampaign $campaign): array
    {
        $findings = [];
        foreach ($campaign->source->blocks as $index => $block) {
            if (! in_array($block['type'] ?? null, ContentSources::SETS, true)) {
                continue;
            }

            $missing = is_int($block['missing'] ?? null) ? $block['missing'] : 0;
            if (ContentSources::items($block) === []) {
                $findings[] = Finding::warning(self::ID, BlockNumber::label($index).' lists nothing, so the email leaves it out. Pick something published on this site, or remove the block.', 'Email guardrail catalog (UAMS-Web/aether-email-builder#20)');
            } elseif ($missing > 0) {
                $findings[] = Finding::warning(self::ID, BlockNumber::label($index)." leaves out {$missing} picked ".($missing === 1 ? 'item' : 'items').' not published on this site.', 'Email guardrail catalog (UAMS-Web/aether-email-builder#20)');
            }
        }

        return $findings;
    }
}
