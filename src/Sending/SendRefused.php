<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Sending;

use RuntimeException;

/**
 * A campaign cannot be approved or sent yet, for the reasons listed.
 */
final class SendRefused extends RuntimeException
{
    /**
     * The refusal.
     *
     * @param  string  $intro  What was refused.
     * @param  non-empty-list<string>  $reasons  Each reason, as the person reads it.
     */
    public function __construct(string $intro, public readonly array $reasons)
    {
        parent::__construct($intro.' '.implode(' ', $reasons));
    }
}
