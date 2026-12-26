<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Dispatch;

use UAMSWeb\Aether\EmailBuilder\Lists\CampaignList;
use UAMSWeb\Aether\EmailBuilder\Lists\CampaignLists;
use UAMSWeb\Aether\EmailBuilder\Signup\SubscriberLinks;

/**
 * Gives a one-off recipient a signed link that unsubscribes them from every registered list of the send's site.
 *
 * A one-off send has no list of its own, so leaving it means leaving everything the site sends.
 */
final readonly class SiteUnsubscribeLinks implements UnsubscribeLinks
{
    /**
     * The prefix that marks a list registry entry among the lists an unsubscribe link names.
     */
    public const string REGISTRY_PREFIX = 'campaign-list:';

    /**
     * The links.
     *
     * @param  SubscriberLinks  $links  Builds the signed links.
     * @param  CampaignLists  $lists  The list registry.
     */
    public function __construct(
        private SubscriberLinks $links,
        private CampaignLists $lists,
    ) {}

    /**
     * {@inheritDoc}
     */
    public function link(Recipient $recipient, SendRecord $record): string
    {
        $lists = array_map(static fn (CampaignList $list): string => self::REGISTRY_PREFIX.$list->id, $this->lists->inSite($record->site));

        return $this->links->unsubscribe($recipient->email, $record->site, $lists);
    }
}
