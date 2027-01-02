<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Dispatch;

/**
 * Hands a send to lists to the list service's dispatcher, and a one-off send to the mailer's.
 */
final readonly class RoutingDispatcher implements CampaignDispatcher
{
    /**
     * The dispatcher.
     *
     * @param  CampaignDispatcher  $lists  Sends to lists, such as Sendy.
     * @param  CampaignDispatcher  $oneOff  Sends to a one-off send's own recipients.
     */
    public function __construct(
        private CampaignDispatcher $lists,
        private CampaignDispatcher $oneOff,
    ) {}

    /**
     * The list service's name, for a send that names no audience yet.
     */
    public function service(): string
    {
        return $this->lists->service();
    }

    /**
     * {@inheritDoc}
     */
    public function dispatch(SendRecord $record): DispatchResult
    {
        return ($record->isOneOff() ? $this->oneOff : $this->lists)->dispatch($record);
    }

    /**
     * The dispatcher that sends a one-off send a batch at a time, or null when it sends it whole.
     *
     * @param  SendRecord  $record  The send.
     */
    public function batched(SendRecord $record): ?BatchedDispatcher
    {
        return $record->isOneOff() && $this->oneOff instanceof BatchedDispatcher ? $this->oneOff : null;
    }
}
