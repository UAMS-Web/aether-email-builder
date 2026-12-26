<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Dispatch;

use UAMSWeb\Aether\EmailBuilder\Signup\SubscriberLinks;

/**
 * Gives a one-off recipient a signed link that unsubscribes them from every registered list of the send's site.
 *
 * A one-off send has no list of its own, so leaving it means leaving everything the site sends.
 * The link names the site's lists as one name, resolved when it is followed, so a list added or
 * removed since the send changes what it leaves rather than breaking it.
 */
final readonly class SiteUnsubscribeLinks implements UnsubscribeLinks
{
    /**
     * The name an unsubscribe link gives for every registered list of its site.
     */
    public const string SITE_LISTS = 'campaign-lists:site';

    /**
     * The links.
     *
     * @param  SubscriberLinks  $links  Builds the signed links.
     */
    public function __construct(
        private SubscriberLinks $links,
    ) {}

    /**
     * {@inheritDoc}
     */
    public function link(Recipient $recipient, SendRecord $record): string
    {
        return $this->links->unsubscribe($recipient->email, $record->site, [self::SITE_LISTS]);
    }
}
