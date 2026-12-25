<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Signup;

use RuntimeException;
use Throwable;

/**
 * Sendy could not be reached, or refused a request. The message never carries a subscriber's address.
 */
final class SendyException extends RuntimeException
{
    /**
     * The exception.
     *
     * @param  string  $message  What went wrong, naming the list but never the address.
     * @param  bool  $permanent  Whether Sendy refused the address itself, so trying again cannot help.
     * @param  Throwable|null  $previous  The exception that caused it.
     */
    public function __construct(string $message, public readonly bool $permanent = false, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
