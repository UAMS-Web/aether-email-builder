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
     * Hold the placeholder the sending service replaces with each recipient's unsubscribe address.
     *
     * @param  string  $placeholder  The placeholder, such as `[unsubscribe]`.
     */
    public function __construct(private string $placeholder) {}

    /**
     * {@inheritDoc}
     */
    public function check(PreflightCampaign $campaign): array
    {
        if (! $campaign->compiled instanceof CompiledCampaign) {
            return [];
        }

        // The HTML part links to it, and the text part spells it out
        $missing = [];
        if (! str_contains($campaign->compiled->html->html, 'href="'.e($this->placeholder).'"')) {
            $missing[] = 'HTML';
        }

        if (! str_contains($campaign->compiled->text, $this->placeholder)) {
            $missing[] = 'text';
        }

        return $missing === [] ? [] : [Finding::blocker(
            self::ID,
            'The compiled '.implode(' and ', $missing).(count($missing) === 1 ? ' part has' : ' parts have')." no unsubscribe link to {$this->placeholder}.",
            'CAN-SPAM Act, 15 U.S.C. 7704(a)(3) and (a)(5)(A)(ii): a commercial email offers a functioning way to opt out',
        )];
    }
}
