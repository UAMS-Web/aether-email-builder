<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Preflight\Rules;

use Statamic\Entries\Entry;
use UAMSWeb\Aether\EmailBuilder\Lists\CampaignList;
use UAMSWeb\Aether\EmailBuilder\Lists\CampaignLists;
use UAMSWeb\Aether\EmailBuilder\Preflight\Finding;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightCampaign;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRule;

/**
 * Block a campaign to a list whose last complaint rate went over the limit, until someone reviews it.
 *
 * The rate is the one recorded on the list's registry entry. A list whose rate someone has
 * reviewed, by turning on its **Complaint rate reviewed** toggle, is cleared; entering a new
 * rate turns the toggle off again.
 */
final readonly class ComplaintRate implements PreflightRule
{
    /**
     * The rule's identifier.
     */
    public const string ID = 'generic.complaint_rate';

    /**
     * The authority the rule enforces.
     */
    private const string AUTHORITY = 'Gmail and Yahoo bulk sender requirements (2024): keep the spam complaint rate below 0.3%';

    /**
     * The rule.
     *
     * @param  CampaignLists  $lists  The list registry.
     * @param  float  $limit  The highest complaint rate, in percent, that does not block.
     */
    public function __construct(
        private CampaignLists $lists,
        private float $limit,
    ) {}

    /**
     * {@inheritDoc}
     */
    public function check(PreflightCampaign $campaign): array
    {
        $entry = $campaign->entry;
        if (! $entry instanceof Entry) {
            return [];
        }

        $value = $entry->hasSupplement(CampaignLists::CAMPAIGN_FIELD) ? $entry->getSupplement(CampaignLists::CAMPAIGN_FIELD) : $entry->value(CampaignLists::CAMPAIGN_FIELD);
        $findings = [];
        foreach (CampaignLists::idsIn($value) as $id) {
            $list = $this->lists->find($id);
            if ($list instanceof CampaignList && $list->lastComplaintRate !== null && $list->lastComplaintRate > $this->limit && ! $list->complaintRateReviewed) {
                $findings[] = Finding::blocker(self::ID, "The list {$list->title} had a complaint rate of {$list->lastComplaintRate}% on its last send, over {$this->limit}%. Review its complaints in Sendy, then mark its rate reviewed in the list registry.", self::AUTHORITY);
            }
        }

        return $findings;
    }
}
