<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Dispatch;

use InvalidArgumentException;

/**
 * Who a send is from: a from name and address from the approved sender list, and a reply-to address.
 */
final readonly class Sender
{
    /**
     * The sender.
     *
     * @param  string  $name  The from name.
     * @param  string  $email  The from address.
     * @param  string  $replyTo  The reply-to address.
     *
     * @throws InvalidArgumentException When the name is empty or holds a line break, or an address is not one.
     */
    public function __construct(
        public string $name,
        public string $email,
        public string $replyTo,
    ) {
        if (trim($name) === '' || preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
            throw new InvalidArgumentException('A sender needs a from name on one line.');
        }

        foreach (['from' => $email, 'reply-to' => $replyTo] as $part => $address) {
            if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
                throw new InvalidArgumentException("The sender's {$part} address '{$address}' is not an email address.");
            }
        }
    }
}
