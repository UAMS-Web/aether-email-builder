<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Preflight\Rules;

use UAMSWeb\Aether\EmailBuilder\Preflight\Finding;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightCampaign;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRule;

/**
 * Block a campaign whose sending site has no postal address for the footer, naming where to add one.
 */
final readonly class PostalAddress implements PreflightRule
{
    /**
     * The rule's identifier.
     */
    public const string ID = 'generic.postal_address';

    /**
     * {@inheritDoc}
     */
    public function check(PreflightCampaign $campaign): array
    {
        $brand = $campaign->source->brand;
        if ($brand->hasPostalAddress()) {
            return [];
        }

        $where = trim($brand->postalAddressSource) !== '' ? $brand->postalAddressSource : "the brand values of the site '{$brand->siteName}'";

        return [Finding::blocker(
            self::ID,
            "The sending site has no postal address for the footer. Add one to {$where}.",
            'CAN-SPAM Act, 15 U.S.C. 7704(a)(5)(A)(iii): a commercial email carries a valid physical postal address of the sender',
        )];
    }
}
