<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Preflight;

/**
 * A check a campaign must pass before it is sent.
 *
 * A rule returns what it found: nothing when the campaign passes, otherwise a
 * blocker or a warning that names the rule, says what to fix, and cites the
 * authority the rule enforces. The add-on's own rules are in
 * {@see Rules\GenericRules}; a host adds its own through {@see PreflightRules::add()}.
 */
interface PreflightRule
{
    /**
     * Check a campaign.
     *
     * @param  PreflightCampaign  $campaign  The campaign, with its compiled parts when it compiles.
     * @return list<Finding> What the rule found, empty when the campaign passes.
     */
    public function check(PreflightCampaign $campaign): array;
}
