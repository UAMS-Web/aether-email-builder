<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Dispatch;

use RuntimeException;
use UAMSWeb\Aether\EmailBuilder\Lists\CampaignList;
use UAMSWeb\Aether\EmailBuilder\Lists\CampaignLists;
use UAMSWeb\Aether\EmailBuilder\Signup\SendyClient;
use UAMSWeb\Aether\EmailBuilder\Signup\SendyException;

/**
 * Asks Sendy each recipient's standing on every registered list of the send's site.
 *
 * A recipient unsubscribed, bounced or complained on any of those lists is dropped. A soft bounce
 * is a passing failure, and an address on none of the lists has never asked anything, so both stay.
 */
final readonly class SendySuppression implements Suppression
{
    /**
     * The standings that stop a send to an address.
     *
     * @var list<string>
     */
    public const array DROPPED = ['Unsubscribed', 'Bounced', 'Complained'];

    /**
     * The check.
     *
     * @param  SendyClient  $sendy  Reaches Sendy.
     * @param  CampaignLists  $lists  The list registry.
     */
    public function __construct(
        private SendyClient $sendy,
        private CampaignLists $lists,
    ) {}

    /**
     * {@inheritDoc}
     */
    public function keep(array $recipients, string $site): array
    {
        $listIds = array_values(array_unique(array_filter(array_map(static fn (CampaignList $list): string => $list->sendyListId, $this->lists->inSite($site)), static fn (string $id): bool => $id !== '')));

        $kept = [];
        foreach ($recipients as $recipient) {
            if (! $this->dropped($recipient, $listIds)) {
                $kept[] = $recipient;
            }
        }

        return $kept;
    }

    /**
     * Whether any of the lists has the recipient unsubscribed, bounced or complained.
     *
     * @param  Recipient  $recipient  The recipient.
     * @param  list<string>  $listIds  Sendy's identifiers of the site's lists.
     *
     * @throws RuntimeException When Sendy cannot answer, naming the list but not the address.
     */
    private function dropped(Recipient $recipient, array $listIds): bool
    {
        foreach ($listIds as $listId) {
            try {
                $status = $this->sendy->status($recipient->email, $listId);
            } catch (SendyException) {
                throw new RuntimeException("Sendy could not say whether a recipient may be sent to on the list '{$listId}'.");
            }

            if (in_array($status, self::DROPPED, true)) {
                return true;
            }
        }

        return false;
    }
}
