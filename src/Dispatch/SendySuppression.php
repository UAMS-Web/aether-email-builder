<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Dispatch;

use RuntimeException;
use UAMSWeb\Aether\EmailBuilder\Lists\CampaignList;
use UAMSWeb\Aether\EmailBuilder\Lists\CampaignLists;
use UAMSWeb\Aether\EmailBuilder\Sending\SendStore;
use UAMSWeb\Aether\EmailBuilder\Signup\SendyClient;
use UAMSWeb\Aether\EmailBuilder\Signup\SendyException;

/**
 * Drops each recipient who opted out of the site's one-off sends, then asks Sendy the standing of
 * the rest on every registered list of the send's site.
 *
 * A recipient unsubscribed, bounced or complained on any of those lists is dropped. A soft bounce
 * is a passing failure, and an address on none of the lists has asked nothing there, so both stay
 * unless the add-on's own opt-out record names them.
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
     * @param  SendStore  $store  Holds the one-off opt-outs.
     */
    public function __construct(
        private SendyClient $sendy,
        private CampaignLists $lists,
        private SendStore $store,
    ) {}

    /**
     * {@inheritDoc}
     *
     * Every recipient's standing on every list is asked a few at a time, so a one-off of a few
     * hundred addresses is checked in seconds.
     *
     * @throws RuntimeException When the opt-out record cannot be read, or Sendy cannot answer.
     */
    public function keep(array $recipients, string $site): array
    {
        $recipients = array_values(array_filter($recipients, fn (Recipient $recipient): bool => ! $this->store->optedOut($site, $recipient->email)));
        $listIds = array_values(array_unique(array_filter(array_map(static fn (CampaignList $list): string => $list->sendyListId, $this->lists->inSite($site)), static fn (string $id): bool => $id !== '')));
        $queries = [];
        foreach ($recipients as $index => $recipient) {
            foreach ($listIds as $listId) {
                $queries[] = ['email' => $recipient->email, 'list' => $listId, 'recipient' => $index];
            }
        }

        try {
            $statuses = $this->sendy->statuses(array_map(static fn (array $query): array => ['email' => $query['email'], 'list' => $query['list']], $queries));
        } catch (SendyException $sendyException) {
            throw new RuntimeException('Sendy could not say whether every recipient may be sent to: '.$sendyException->getMessage(), $sendyException->getCode(), $sendyException);
        }

        $dropped = [];
        foreach ($queries as $key => $query) {
            if (in_array($statuses[$key] ?? null, self::DROPPED, true)) {
                $dropped[$query['recipient']] = true;
            }
        }

        return array_values(array_filter($recipients, static fn (int $index): bool => ! isset($dropped[$index]), ARRAY_FILTER_USE_KEY));
    }
}
