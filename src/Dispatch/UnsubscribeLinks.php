<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Dispatch;

/**
 * Gives each recipient of a one-off send their own working unsubscribe link.
 */
interface UnsubscribeLinks
{
    /**
     * The recipient's unsubscribe link for a send.
     *
     * @param  Recipient  $recipient  The recipient.
     * @param  SendRecord  $record  The send.
     */
    public function link(Recipient $recipient, SendRecord $record): string;
}
