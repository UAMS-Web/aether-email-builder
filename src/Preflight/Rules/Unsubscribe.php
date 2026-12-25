<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Preflight\Rules;

use UAMSWeb\Aether\EmailBuilder\Compiler\CompiledCampaign;
use UAMSWeb\Aether\EmailBuilder\Preflight\Finding;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightCampaign;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRule;

/**
 * Block a compiled campaign whose HTML or text part does not have exactly one unsubscribe link.
 *
 * The footer always carries one, so a missing link guards the compiler, and a second one is a
 * link in the content sent to the placeholder.
 */
final readonly class Unsubscribe implements PreflightRule
{
    /**
     * The rule's identifier.
     */
    public const string ID = 'generic.unsubscribe';

    /**
     * The law the rule enforces.
     */
    private const string AUTHORITY = 'CAN-SPAM Act, 15 U.S.C. 7704(a)(3) and (a)(5)(A)(ii): a commercial email offers a functioning way to opt out';

    /**
     * {@inheritDoc}
     */
    public function check(PreflightCampaign $campaign): array
    {
        if (! $campaign->compiled instanceof CompiledCampaign) {
            return [];
        }

        // The HTML part links to the placeholder the compiler wrote, and the text part spells it out
        $placeholder = $campaign->unsubscribe;
        $counts = [
            'HTML' => substr_count($campaign->compiled->html->html, 'href="'.e($placeholder).'"'),
            'text' => substr_count($campaign->compiled->text, $placeholder),
        ];
        $missing = array_keys(array_filter($counts, fn (int $count): bool => $count === 0));
        $findings = [];
        if ($missing !== []) {
            $findings[] = Finding::blocker(
                self::ID,
                'The compiled '.implode(' and ', $missing).(count($missing) === 1 ? ' part has' : ' parts have')." no unsubscribe link to {$placeholder}.",
                self::AUTHORITY,
            );
        }

        // More than one is a second opt-out the reader may not expect, or a content link sent to the placeholder by mistake
        foreach (array_filter($counts, fn (int $count): bool => $count > 1) as $part => $count) {
            $findings[] = Finding::blocker(
                self::ID,
                "The compiled {$part} part has {$count} unsubscribe links to {$placeholder}; it needs exactly one, the footer's. Remove the placeholder from the content.",
                self::AUTHORITY,
            );
        }

        return $findings;
    }
}
