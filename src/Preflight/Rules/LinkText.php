<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Preflight\Rules;

use UAMSWeb\Aether\EmailBuilder\Links\LinkPass;
use UAMSWeb\Aether\EmailBuilder\Preflight\Finding;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightCampaign;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRule;

/**
 * Warns on link and button text that does not say where the link goes, such as "click here".
 */
final readonly class LinkText implements PreflightRule
{
    /**
     * The rule's identifier.
     */
    public const string ID = 'generic.link_text';

    /**
     * Link text that says nothing about where the link goes, compared lowercased and without punctuation.
     */
    private const array VAGUE = ['click', 'click here', 'click this', 'continue', 'details', 'go', 'go here', 'here', 'learn more', 'link', 'more', 'more info', 'more information', 'read more', 'see more', 'this', 'this link', 'this page'];

    /**
     * Warn on each link and button whose text is vague, or that has none.
     *
     * @param  PreflightCampaign  $campaign  The campaign.
     * @return list<Finding>
     */
    public function check(PreflightCampaign $campaign): array
    {
        $findings = [];
        foreach (LinkPass::links($campaign->source->blocks) as $link) {
            $text = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($link['text'])));
            if ($text === '' || in_array($text, self::VAGUE, true)) {
                $findings[] = Finding::warning(
                    self::ID,
                    Links::name($link).($text === '' ? ' has no text' : ' does not say where it goes').'. Use text that names the page or action, such as "Read the clinic hours".',
                    'WCAG 2.1 success criterion 2.4.4 (Link Purpose (In Context)), level A, the same criterion Section 508 adopts from WCAG 2.0',
                );
            }
        }

        return $findings;
    }
}
