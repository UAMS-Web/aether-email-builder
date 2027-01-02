<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Dispatch;

/**
 * Finds the dispatcher that sends a send a batch at a time, if there is one.
 */
final class Batching
{
    /**
     * The dispatcher to send a send in batches with, or null when the send goes to its dispatcher whole.
     *
     * A send to lists goes whole, as does a one-off through a dispatcher that does not batch.
     *
     * @param  CampaignDispatcher  $dispatcher  The configured dispatcher.
     * @param  SendRecord  $record  The send.
     */
    public static function for(CampaignDispatcher $dispatcher, SendRecord $record): ?BatchedDispatcher
    {
        if ($dispatcher instanceof RoutingDispatcher) {
            return $dispatcher->batched($record);
        }

        return $record->isOneOff() && $dispatcher instanceof BatchedDispatcher ? $dispatcher : null;
    }
}
