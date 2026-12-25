<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Dispatch;

/**
 * How a send's opens and clicks are tracked.
 */
enum Tracking: string
{
    /**
     * Opens and clicks are counted, but not tied to a recipient. The default.
     */
    case Aggregate = 'aggregate';

    /**
     * Opens and clicks are tied to each recipient, which needs a recorded justification.
     */
    case PerRecipient = 'per_recipient';
}
