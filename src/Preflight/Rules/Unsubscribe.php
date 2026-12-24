<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Preflight\Rules;

use UAMSWeb\Aether\EmailBuilder\Compiler\CompiledCampaign;
use UAMSWeb\Aether\EmailBuilder\Preflight\Finding;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightCampaign;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRule;

/**
 * Block a compiled campaign whose HTML or text part lacks the unsubscribe link.
 *
 * The footer always carries it, so this guards the compiler rather than the editor.
 */
final readonly class Unsubscribe implements PreflightRule
{
    /**
     * The rule's identifier.
     */
    public const string ID = 'generic.unsubscribe';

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
        $missing = [];
        if (! str_contains($campaign->compiled->html->html, 'href="'.e($placeholder).'"')) {
            $missing[] = 'HTML';
        }

        if (! str_contains($campaign->compiled->text, $placeholder)) {
            $missing[] = 'text';
        }

        return $missing === [] ? [] : [Finding::blocker(
            self::ID,
            'The compiled '.implode(' and ', $missing).(count($missing) === 1 ? ' part has' : ' parts have')." no unsubscribe link to {$placeholder}.",
            'CAN-SPAM Act, 15 U.S.C. 7704(a)(3) and (a)(5)(A)(ii): a commercial email offers a functioning way to opt out',
        )];
    }
}
