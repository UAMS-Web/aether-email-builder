<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Dispatch;

use RuntimeException;

/**
 * Drops from a one-off send each recipient who has asked, or been made, to stop getting a site's email.
 */
interface Suppression
{
    /**
     * The recipients still to be sent to, in their order.
     *
     * @param  list<Recipient>  $recipients  The recipients.
     * @param  string  $site  The handle of the site the send is from.
     * @return list<Recipient>
     *
     * @throws RuntimeException When a recipient's standing cannot be read, so nobody may be sent to.
     */
    public function keep(array $recipients, string $site): array;
}
