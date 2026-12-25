<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Signup;

use RuntimeException;

/**
 * A public signup link was changed, sealed for another purpose, or has expired.
 */
final class InvalidLink extends RuntimeException
{
    /**
     * The link, refused for its reason.
     *
     * @param  bool  $expired  Whether it was refused for its age rather than its signature.
     */
    private function __construct(public readonly bool $expired)
    {
        parent::__construct($expired ? 'The link has expired.' : 'The link is not valid.');
    }

    /**
     * A link whose signature or contents do not hold.
     */
    public static function tampered(): self
    {
        return new self(false);
    }

    /**
     * A link past its expiry.
     */
    public static function expired(): self
    {
        return new self(true);
    }
}
